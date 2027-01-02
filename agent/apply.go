package main

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"log"
	"math/big"
	"net"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

const (
	wgInterface   = "wg-mikhmon"
	ovpnInterface = "tun-mikhmon"
)

func validWireGuardPublicKey(key string) bool {
	if len(key) != 44 {
		return false
	}
	raw, err := base64.StdEncoding.DecodeString(key)
	if err != nil || len(raw) != 32 {
		return false
	}
	if base64.StdEncoding.EncodeToString(raw) != key {
		return false
	}
	allZero := true
	for _, b := range raw {
		if b != 0 {
			allZero = false
			break
		}
	}
	return !allZero
}

func validOpenVPNUsername(username string) bool {
	return safeUsernamePattern.MatchString(username) && filepath.Base(username) == username
}

func validateSnapshot(snapshot Snapshot) error {
	if snapshot.Network != "10.77.0.0/16" || snapshot.HubIP != "10.77.0.1" || snapshot.GodIP != "10.77.0.2" || snapshot.AppIP != "10.77.0.3" {
		return fmt.Errorf("jaringan VPN tidak sesuai desain")
	}
	if snapshot.WireGuardPort < 1024 || snapshot.WireGuardPort > 65535 || snapshot.OpenVPNPort < 1024 || snapshot.OpenVPNPort > 65535 {
		return fmt.Errorf("port VPN tidak valid")
	}
	seenAddress := map[string]bool{snapshot.HubIP: true, snapshot.GodIP: true, snapshot.AppIP: true}
	allocations := map[int]Allocation{}
	for _, allocation := range snapshot.Allocations {
		if allocation.AccountID <= 0 || !validIP(allocation.RouterIP) || !validIP(allocation.OwnerIP) {
			return fmt.Errorf("alokasi tenant tidak valid")
		}
		if allocation.APIPort < 1 || allocation.APIPort > 65535 || allocation.WinboxPort < 1024 || allocation.WinboxPort > 65535 {
			return fmt.Errorf("port tenant tidak valid")
		}
		if seenAddress[allocation.RouterIP] || seenAddress[allocation.OwnerIP] {
			return fmt.Errorf("alamat tenant bentrok")
		}
		seenAddress[allocation.RouterIP] = true
		seenAddress[allocation.OwnerIP] = true
		allocations[allocation.AccountID] = allocation
	}
	for _, peer := range snapshot.Peers {
		if !validIP(peer.Address) || peer.Generation < 1 {
			return fmt.Errorf("peer VPN tidak valid")
		}
		if peer.Kind == "god" {
			if peer.AccountID != 0 || peer.Address != snapshot.GodIP || peer.Protocol != "wireguard" {
				return fmt.Errorf("peer god tidak valid")
			}
		} else {
			allocation, ok := allocations[peer.AccountID]
			if !ok {
				return fmt.Errorf("peer tanpa alokasi")
			}
			if peer.Kind == "router" && peer.Address != allocation.RouterIP {
				return fmt.Errorf("alamat router tidak sesuai alokasi")
			}
			if peer.Kind == "owner" && (peer.Address != allocation.OwnerIP || peer.Protocol != "wireguard") {
				return fmt.Errorf("alamat owner tidak sesuai alokasi")
			}
			if peer.Kind != "router" && peer.Kind != "owner" {
				return fmt.Errorf("jenis peer tidak dikenal")
			}
		}
		if peer.Protocol == "wireguard" && !validWireGuardPublicKey(peer.PublicKey) {
			return fmt.Errorf("kunci publik WireGuard tidak valid")
		}
		if peer.Protocol == "openvpn" && !validOpenVPNUsername(peer.Username) {
			return fmt.Errorf("username OpenVPN tidak valid")
		}
		if peer.Protocol != "wireguard" && peer.Protocol != "openvpn" {
			return fmt.Errorf("protokol peer tidak dikenal")
		}
	}
	return nil
}

func (a *Agent) applySnapshot(snapshot Snapshot, recordPrevious bool) error {
	sortSnapshot(&snapshot)
	if err := validateSnapshot(snapshot); err != nil {
		return err
	}
	previous, previousErr := a.loadSnapshot("desired.json")
	var prevPtr *Snapshot
	if previousErr == nil {
		prevPtr = &previous
	}
	if err := a.applySnapshotInternal(snapshot, prevPtr); err != nil {
		if previousErr == nil {
			_ = a.applySnapshotInternal(previous, &snapshot)
		}
		return err
	}
	if recordPrevious && previousErr == nil && previous.Version != snapshot.Version {
		_ = a.saveSnapshot("previous.json", previous)
	}
	return a.saveSnapshot("desired.json", snapshot)
}

func (a *Agent) applySnapshotInternal(snapshot Snapshot, previous *Snapshot) error {
	ctx, cancel := context.WithTimeout(context.Background(), 25*time.Second)
	defer cancel()
	// Catat keinginan sejak awal. Bila langkah sebelum OpenVPN gagal,
	// healthcheck tetap melaporkan tidak sehat sampai OpenVPN benar
	// benar berjalan, bukan hijau karena prosesnya belum pernah ada.
	// Rollback menimpa catatan ini dengan snapshot sebelumnya.
	a.ovpnMu.Lock()
	desired := snapshot
	a.ovpnDesired = &desired
	a.ovpnMu.Unlock()
	a.wgMu.Lock()
	a.wgDesired = true
	a.wgMu.Unlock()
	if err := a.ensureBaseNetwork(ctx, snapshot); err != nil {
		return err
	}
	// Firewall dipasang sebelum peer dan route diubah. Freeze dan
	// revoke langsung tertutup policy drop, sedangkan tenant baru
	// hanya mendapat izin ke alamatnya sendiri sebelum peer-nya ada.
	// Bila langkah sesudahnya gagal, applySnapshot mengembalikan
	// snapshot sebelumnya termasuk firewall-nya.
	if err := a.applyFirewall(ctx, snapshot, previous); err != nil {
		return err
	}
	if err := a.applyWireGuard(ctx, snapshot); err != nil {
		return err
	}
	if err := a.applyOpenVPN(ctx, snapshot); err != nil {
		return err
	}
	if err := a.applyRoutes(ctx, snapshot); err != nil {
		return err
	}
	a.pruneRevokedAuth(snapshot)
	a.killDisabledOpenVPNClients(snapshot)
	return nil
}

func commandOK(ctx context.Context, name string, args ...string) bool {
	_, err := run(ctx, name, args...)
	return err == nil
}

func (a *Agent) ensureBaseNetwork(ctx context.Context, snapshot Snapshot) error {
	_, _ = run(ctx, "sysctl", "-w", "net.ipv4.ip_forward=1")
	_, _ = run(ctx, "sysctl", "-w", "net.ipv4.conf.all.rp_filter=1")
	if fwd, err := os.ReadFile("/proc/sys/net/ipv4/ip_forward"); err == nil && strings.TrimSpace(string(fwd)) != "1" {
		return fmt.Errorf("net.ipv4.ip_forward tidak aktif (harus 1 pada container pemilik namespace)")
	}
	for _, address := range []string{snapshot.HubIP + "/32", snapshot.AppIP + "/32"} {
		if _, err := run(ctx, "ip", "addr", "replace", address, "dev", "lo"); err != nil {
			return err
		}
	}
	a.wgMu.Lock()
	wgStale := a.wgUserspace && (a.wg == nil || !a.wg.running())
	a.wgMu.Unlock()
	if wgStale && commandOK(ctx, "ip", "link", "show", wgInterface) {
		// Interface sisa proses wireguard-go yang sudah mati tidak
		// boleh dianggap sehat. Hapus supaya dibuat ulang tersupervisi.
		_, _ = run(ctx, "ip", "link", "del", wgInterface)
	}
	if !commandOK(ctx, "ip", "link", "show", wgInterface) {
		if _, err := run(ctx, "ip", "link", "add", wgInterface, "type", "wireguard"); err != nil {
			// Kernel lab atau VPS tertentu tidak punya modul WireGuard.
			// wireguard-go memberi interface TUN yang sama untuk wg syncconf.
			// Proses cadangan ini disupervisi: exit tidak terduga
			// mengulang apply snapshot keinginan dengan backoff, dan
			// healthcheck tidak sehat selama prosesnya mati.
			if startErr := a.startWireGuardGo(ctx); startErr != nil {
				a.scheduleWireGuardRetry()
				return startErr
			}
		} else {
			a.wgMu.Lock()
			a.wgUserspace = false
			a.wgMu.Unlock()
		}
	}
	if _, err := run(ctx, "ip", "addr", "replace", snapshot.HubIP+"/32", "dev", wgInterface); err != nil {
		return err
	}
	if _, err := run(ctx, "ip", "link", "set", wgInterface, "up"); err != nil {
		return err
	}
	return nil
}

func (a *Agent) materialForPeer(peer Peer) (Material, error) {
	data, err := os.ReadFile(a.path(materialPath(peer)))
	if err != nil {
		return Material{}, err
	}
	var material Material
	err = json.Unmarshal(data, &material)
	return material, err
}

func (a *Agent) applyWireGuard(ctx context.Context, snapshot Snapshot) error {
	private, err := os.ReadFile(a.path("hub.key"))
	if err != nil {
		return err
	}
	var config strings.Builder
	config.WriteString("[Interface]\n")
	config.WriteString("PrivateKey = " + strings.TrimSpace(string(private)) + "\n")
	config.WriteString("ListenPort = " + strconv.Itoa(snapshot.WireGuardPort) + "\n")
	frozen := map[int]bool{}
	for _, allocation := range snapshot.Allocations {
		if !allocation.Active {
			frozen[allocation.AccountID] = true
		}
	}
	for _, peer := range snapshot.Peers {
		// Peer tenant beku tetap dikenal hub, tetapi firewall tidak memberi
		// jalan. Cara ini membuat unfreeze langsung jalan tanpa menunggu
		// rekey WireGuard router. Revoke pada tenant aktif tetap menghapus peer.
		if peer.Protocol != "wireguard" || (!peer.Enabled && !frozen[peer.AccountID]) {
			continue
		}
		config.WriteString("\n[Peer]\n")
		config.WriteString("PublicKey = " + peer.PublicKey + "\n")
		if material, err := a.materialForPeer(peer); err == nil && material.PresharedKey != "" {
			config.WriteString("PresharedKey = " + material.PresharedKey + "\n")
		}
		config.WriteString("AllowedIPs = " + peer.Address + "/32\n")
	}
	path := a.path("wireguard.conf")
	if err := writeAtomic(path, []byte(config.String()), 0600); err != nil {
		return err
	}
	_, err = run(ctx, "wg", "syncconf", wgInterface, path)
	return err
}

func (a *Agent) openVPNConfig(snapshot Snapshot) string {
	return fmt.Sprintf(`port %d
proto tcp-server
mode server
tls-server
dev %s
dev-type tun
topology subnet
ifconfig %s 255.255.0.0
ifconfig-pool 10.77.255.1 10.77.255.254 255.255.0.0
client-config-dir %s
ccd-exclusive
keepalive 10 60
persist-key
persist-tun
ca %s
cert %s
key %s
dh none
ecdh-curve prime256v1
crl-verify %s
auth-user-pass-verify "%s verify-auth" via-env
script-security 3
setenv VPN_AGENT_STATE %s
remote-cert-tls client
tls-version-min 1.2
auth SHA1
cipher AES-256-CBC
data-ciphers AES-256-CBC:AES-128-CBC
management %s unix
status-version 2
status %s 5
verb 3
`, snapshot.OpenVPNPort, ovpnInterface, snapshot.HubIP,
		a.path("ccd"), a.path("ca.crt"), a.path("server.crt"), a.path("server.key"),
		a.path("crl.pem"), os.Args[0], a.stateDir,
		a.path("openvpn-management.sock"), a.path("openvpn-status.log"))
}

// openVPNProcess adalah satu generasi proses OpenVPN. done ditutup
// monitor sesudah Wait selesai dan exitErr terisi, jadi pembaca yang
// menunggu done aman membaca exitErr tanpa kunci tambahan.
type openVPNProcess struct {
	cmd             *exec.Cmd
	hash            string
	done            chan struct{}
	startedAt       time.Time
	exitedAt        time.Time
	exitErr         error
	intentionalStop bool
	failedStart     bool
}

func (p *openVPNProcess) running() bool {
	select {
	case <-p.done:
		return false
	default:
		return true
	}
}

func openVPNConfigHash(config string) string {
	return fmt.Sprintf("%x", sha256.Sum256([]byte(config)))
}

func openVPNRestartDelay(restarts int) time.Duration {
	if restarts < 1 {
		restarts = 1
	}
	delay := time.Second << min(restarts, 5)
	if delay > 30*time.Second {
		delay = 30 * time.Second
	}
	return delay
}

func (a *Agent) openVPNStatus() map[string]any {
	a.ovpnMu.Lock()
	defer a.ovpnMu.Unlock()
	status := map[string]any{
		"desired":  a.ovpnDesired != nil,
		"running":  false,
		"restarts": a.ovpnRestarts,
	}
	if a.ovpn != nil {
		status["running"] = a.ovpn.running()
		if a.ovpn.cmd != nil && a.ovpn.cmd.Process != nil {
			status["pid"] = a.ovpn.cmd.Process.Pid
		}
		status["started_at"] = a.ovpn.startedAt.UTC().Format(time.RFC3339)
		if !a.ovpn.exitedAt.IsZero() {
			status["last_exit_at"] = a.ovpn.exitedAt.UTC().Format(time.RFC3339)
			if a.ovpn.exitErr != nil {
				status["last_error"] = a.ovpn.exitErr.Error()
			}
		}
	}
	return status
}

// applyOpenVPN membungkus satu percobaan apply. Kegagalan sebelum
// proses baru tercipta, misalnya CRL, konfigurasi, atau exec openvpn
// gagal, tidak punya monitor proses, jadi di sini loop retry backoff
// dijadwalkan. Kegagalan sesudah proses tercipta dimiliki monitor
// proses itu sendiri.
func (a *Agent) applyOpenVPN(ctx context.Context, snapshot Snapshot) error {
	a.ovpnMu.Lock()
	before := a.ovpn
	a.ovpnMu.Unlock()
	err := a.applyOpenVPNOnce(ctx, snapshot)
	if err != nil {
		a.ovpnMu.Lock()
		after := a.ovpn
		a.ovpnMu.Unlock()
		if after == before {
			a.scheduleOpenVPNRetry()
		}
	}
	return err
}

func (a *Agent) applyOpenVPNOnce(ctx context.Context, snapshot Snapshot) error {
	// Catat keinginan dan hash konfigurasi lebih dulu, sebelum CCD
	// dan CRL ditulis. Kegagalan pada langkah awal itu tetap punya
	// hash keinginan yang benar untuk loop retry, bukan hash lama
	// yang membuat retry mengira konfigurasi sudah terpasang.
	config := a.openVPNConfig(snapshot)
	hash := openVPNConfigHash(config)
	a.ovpnMu.Lock()
	desired := snapshot
	a.ovpnDesired = &desired
	a.ovpnDesiredHash = hash
	a.ovpnMu.Unlock()
	ccdDir := a.path("ccd")
	if err := os.MkdirAll(ccdDir, 0700); err != nil {
		return err
	}
	enabled := map[string]Peer{}
	for _, peer := range snapshot.Peers {
		if peer.Enabled && peer.Protocol == "openvpn" {
			enabled[peer.Username] = peer
		}
	}
	entries, _ := os.ReadDir(ccdDir)
	for _, entry := range entries {
		if _, ok := enabled[entry.Name()]; !ok {
			_ = os.Remove(filepath.Join(ccdDir, entry.Name()))
		}
	}
	for username, peer := range enabled {
		if !validOpenVPNUsername(username) {
			return fmt.Errorf("username OpenVPN tidak valid")
		}
		target := filepath.Join(ccdDir, username)
		if filepath.Dir(target) != filepath.Clean(ccdDir) {
			return fmt.Errorf("jalur CCD OpenVPN tidak valid")
		}
		content := fmt.Sprintf("ifconfig-push %s 255.255.0.0\niroute %s 255.255.255.255\n", peer.Address, peer.Address)
		if err := writeAtomic(target, []byte(content), 0600); err != nil {
			return err
		}
	}
	if err := a.writeCRL(snapshot); err != nil {
		return err
	}
	configPath := a.path("openvpn.conf")
	if err := writeAtomic(configPath, []byte(config), 0600); err != nil {
		return err
	}
	// Hash hanya konfigurasi server. Berkas CCD dan CRL dibaca
	// OpenVPN pada tiap koneksi client, dan ccd-exclusive menolak
	// client tanpa CCD, jadi provision, freeze, dan revoke satu
	// tenant tidak perlu me-restart proses dan memutus semua tenant
	// OpenVPN lain. Client lama yang dicabut dimatikan lewat
	// killDisabledOpenVPNClients sesudah apply.
	a.ovpnMu.Lock()
	current := a.ovpn
	a.ovpnMu.Unlock()
	if current != nil && current.hash == hash && current.running() {
		return nil
	}
	if current != nil && current.running() {
		// Konfigurasi server benar benar berubah, misalnya port.
		// Hanya keadaan ini yang me-restart semua client OpenVPN.
		a.stopOpenVPN(current, false)
	}
	return a.startOpenVPN(ctx, snapshot, configPath, hash)
}

func (a *Agent) startOpenVPN(ctx context.Context, snapshot Snapshot, configPath, hash string) error {
	_ = os.Remove(a.path("openvpn-management.sock"))
	cmd := exec.Command("openvpn", "--config", configPath)
	cmd.Stdout = os.Stdout
	cmd.Stderr = os.Stderr
	cmd.Env = append(os.Environ(), "VPN_AGENT_STATE="+a.stateDir, "TZ=UTC")
	if err := cmd.Start(); err != nil {
		return err
	}
	proc := &openVPNProcess{
		cmd:       cmd,
		hash:      hash,
		done:      make(chan struct{}),
		startedAt: time.Now(),
	}
	a.ovpnMu.Lock()
	a.ovpn = proc
	a.ovpnMu.Unlock()
	go a.monitorOpenVPN(proc)
	for i := 0; i < 50; i++ {
		if !proc.running() {
			<-proc.done
			return fmt.Errorf("proses OpenVPN keluar saat start: %v", proc.exitErr)
		}
		if commandOK(ctx, "ip", "link", "show", ovpnInterface) {
			_, _ = run(ctx, "ip", "addr", "replace", snapshot.HubIP+"/32", "dev", ovpnInterface)
			_, _ = run(ctx, "ip", "link", "set", ovpnInterface, "up")
			return nil
		}
		time.Sleep(100 * time.Millisecond)
	}
	// Proses hidup tetapi interface tidak muncul bukan keadaan sehat.
	// Matikan dan tandai gagal start supaya monitor tetap mencoba
	// restart dengan backoff bila tidak ada apply lain yang mengambil
	// alih, dan healthcheck melaporkan tidak sehat selama itu.
	a.stopOpenVPN(proc, true)
	return fmt.Errorf("interface OpenVPN tidak muncul")
}

func (a *Agent) stopOpenVPN(proc *openVPNProcess, failedStart bool) {
	a.ovpnMu.Lock()
	proc.intentionalStop = true
	proc.failedStart = failedStart
	a.ovpnMu.Unlock()
	if proc.cmd == nil || proc.cmd.Process == nil {
		return
	}
	_ = proc.cmd.Process.Signal(os.Interrupt)
	select {
	case <-proc.done:
	case <-time.After(5 * time.Second):
		_ = proc.cmd.Process.Kill()
		<-proc.done
	}
}

// monitorOpenVPN adalah satu satunya pemanggil Wait untuk prosesnya,
// jadi proses yang exit selalu terdeteksi dan tidak menjadi zombie
// yang dianggap sehat. Exit tidak terduga di-restart dengan backoff
// memakai snapshot keinginan terbaru, bukan salinan lama, supaya
// revoke yang terjadi selama backoff tidak hidup lagi.
func (a *Agent) monitorOpenVPN(proc *openVPNProcess) {
	err := proc.cmd.Wait()
	a.ovpnMu.Lock()
	proc.exitedAt = time.Now()
	proc.exitErr = err
	intentional := proc.intentionalStop && !proc.failedStart
	isCurrent := a.ovpn == proc
	if time.Since(proc.startedAt) > time.Minute {
		a.ovpnRestarts = 0
	}
	close(proc.done)
	a.ovpnMu.Unlock()
	if intentional || !isCurrent {
		return
	}
	log.Printf("OpenVPN keluar tidak terduga: %v, restart dijadwalkan dengan backoff", err)
	a.scheduleOpenVPNRetry()
}

// sleepRetry menunggu backoff. Mengembalikan true bila test meminta
// loop berhenti lewat retryStop.
func (a *Agent) sleepRetry(delay time.Duration) bool {
	if a.retryStop == nil {
		time.Sleep(delay)
		return false
	}
	select {
	case <-a.retryStop:
		return true
	case <-time.After(delay):
		return false
	}
}

// scheduleOpenVPNRetry menjalankan satu loop retry backoff terus
// menerus sampai OpenVPN keinginan terbaru benar benar berjalan
// dengan hash konfigurasi keinginan. Restart yang gagal sebelum
// proses mulai, misalnya exec gagal atau berkas state belum siap,
// dicoba lagi, bukan berhenti pada kegagalan pertama. Snapshot yang
// dipakai selalu keinginan terbaru, supaya revoke selama backoff
// tidak hidup lagi.
func (a *Agent) scheduleOpenVPNRetry() {
	a.ovpnMu.Lock()
	if a.ovpnRetryActive {
		a.ovpnRetryPending = true
		a.ovpnMu.Unlock()
		return
	}
	a.ovpnRetryActive = true
	a.ovpnMu.Unlock()
	go a.openVPNRetryLoop()
}

func (a *Agent) openVPNRetryLoop() {
	for {
		a.ovpnMu.Lock()
		a.ovpnRestarts++
		restarts := a.ovpnRestarts
		a.ovpnMu.Unlock()
		delay := openVPNRestartDelay(restarts)
		log.Printf("restart OpenVPN dalam %s (percobaan %d)", delay, restarts)
		if a.sleepRetry(delay) {
			a.ovpnMu.Lock()
			a.ovpnRetryActive = false
			a.ovpnRetryPending = false
			a.ovpnMu.Unlock()
			return
		}
		a.mu.Lock()
		a.ovpnMu.Lock()
		desired := a.ovpnDesired
		desiredHash := a.ovpnDesiredHash
		current := a.ovpn
		a.ovpnMu.Unlock()
		if desired == nil || (current != nil && current.running() && current.hash == desiredHash) {
			a.mu.Unlock()
			a.ovpnMu.Lock()
			if a.ovpnRetryPending {
				a.ovpnRetryPending = false
				a.ovpnMu.Unlock()
				continue
			}
			a.ovpnRetryActive = false
			a.ovpnMu.Unlock()
			return
		}
		before := current
		ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
		err := a.applyOpenVPNOnce(ctx, *desired)
		cancel()
		a.ovpnMu.Lock()
		after := a.ovpn
		a.ovpnMu.Unlock()
		a.mu.Unlock()
		if err == nil || (after != before && after != nil && after.running()) {
			// Berhasil, atau proses baru berjalan dan monitornya
			// yang memiliki restart berikutnya bila ia keluar.
			a.ovpnMu.Lock()
			if a.ovpnRetryPending {
				a.ovpnRetryPending = false
				a.ovpnMu.Unlock()
				continue
			}
			a.ovpnRetryActive = false
			a.ovpnMu.Unlock()
			return
		}
		log.Printf("restart OpenVPN gagal sebelum proses sehat: %v, dicoba lagi dengan backoff", err)
	}
}

func (a *Agent) wireGuardStatus() map[string]any {
	a.wgMu.Lock()
	defer a.wgMu.Unlock()
	status := map[string]any{
		"desired":   a.wgDesired,
		"userspace": a.wgUserspace,
		"running":   false,
		"restarts":  a.wgRestarts,
	}
	if a.wg != nil {
		status["running"] = a.wg.running()
		if a.wg.cmd != nil && a.wg.cmd.Process != nil {
			status["pid"] = a.wg.cmd.Process.Pid
		}
		status["started_at"] = a.wg.startedAt.UTC().Format(time.RFC3339)
		if !a.wg.exitedAt.IsZero() {
			status["last_exit_at"] = a.wg.exitedAt.UTC().Format(time.RFC3339)
			if a.wg.exitErr != nil {
				status["last_error"] = a.wg.exitErr.Error()
			}
		}
	}
	return status
}

func (a *Agent) startWireGuardGo(ctx context.Context) error {
	cmd := exec.Command("wireguard-go", wgInterface)
	cmd.Stdout = os.Stdout
	cmd.Stderr = os.Stderr
	if err := cmd.Start(); err != nil {
		a.wgMu.Lock()
		a.wgUserspace = true
		a.wgMu.Unlock()
		return err
	}
	proc := &openVPNProcess{
		cmd:       cmd,
		done:      make(chan struct{}),
		startedAt: time.Now(),
	}
	a.wgMu.Lock()
	a.wg = proc
	a.wgUserspace = true
	a.wgMu.Unlock()
	go a.monitorWireGuardGo(proc)
	for i := 0; i < 50; i++ {
		if !proc.running() {
			<-proc.done
			return fmt.Errorf("wireguard-go keluar saat start: %v", proc.exitErr)
		}
		if commandOK(ctx, "ip", "link", "show", wgInterface) {
			return nil
		}
		time.Sleep(100 * time.Millisecond)
	}
	a.stopWireGuardGo(proc, true)
	return fmt.Errorf("interface wireguard-go tidak muncul")
}

func (a *Agent) stopWireGuardGo(proc *openVPNProcess, failedStart bool) {
	a.wgMu.Lock()
	proc.intentionalStop = true
	proc.failedStart = failedStart
	a.wgMu.Unlock()
	if proc.cmd == nil || proc.cmd.Process == nil {
		return
	}
	_ = proc.cmd.Process.Signal(os.Interrupt)
	select {
	case <-proc.done:
	case <-time.After(5 * time.Second):
		_ = proc.cmd.Process.Kill()
		<-proc.done
	}
}

func (a *Agent) monitorWireGuardGo(proc *openVPNProcess) {
	err := proc.cmd.Wait()
	a.wgMu.Lock()
	proc.exitedAt = time.Now()
	proc.exitErr = err
	intentional := proc.intentionalStop && !proc.failedStart
	isCurrent := a.wg == proc
	if time.Since(proc.startedAt) > time.Minute {
		a.wgRestarts = 0
	}
	close(proc.done)
	a.wgMu.Unlock()
	if intentional || !isCurrent {
		return
	}
	log.Printf("wireguard-go keluar tidak terduga: %v, restart dijadwalkan dengan backoff", err)
	a.scheduleWireGuardRetry()
}

// scheduleWireGuardRetry mengulang apply snapshot keinginan terbaru
// dengan backoff terus menerus sampai wireguard-go berjalan lagi.
// Apply penuh dipakai karena interface baru kehilangan alamat,
// konfigurasi peer, dan route interface lama.
func (a *Agent) scheduleWireGuardRetry() {
	a.wgMu.Lock()
	if a.wgRetryActive {
		a.wgRetryPending = true
		a.wgMu.Unlock()
		return
	}
	a.wgRetryActive = true
	a.wgMu.Unlock()
	go a.wireGuardRetryLoop()
}

func (a *Agent) wireGuardRetryLoop() {
	for {
		a.wgMu.Lock()
		a.wgRestarts++
		restarts := a.wgRestarts
		a.wgMu.Unlock()
		delay := openVPNRestartDelay(restarts)
		log.Printf("restart wireguard-go dalam %s (percobaan %d)", delay, restarts)
		if a.sleepRetry(delay) {
			a.wgMu.Lock()
			a.wgRetryActive = false
			a.wgRetryPending = false
			a.wgMu.Unlock()
			return
		}
		a.mu.Lock()
		a.wgMu.Lock()
		desired := a.wgDesired
		userspace := a.wgUserspace
		current := a.wg
		a.wgMu.Unlock()
		a.ovpnMu.Lock()
		snapshot := a.ovpnDesired
		a.ovpnMu.Unlock()
		if !desired || !userspace || snapshot == nil || (current != nil && current.running()) {
			a.mu.Unlock()
			a.wgMu.Lock()
			if a.wgRetryPending {
				a.wgRetryPending = false
				a.wgMu.Unlock()
				continue
			}
			a.wgRetryActive = false
			a.wgMu.Unlock()
			return
		}
		err := a.applySnapshotInternal(*snapshot, nil)
		a.mu.Unlock()
		if err == nil {
			a.wgMu.Lock()
			if a.wgRetryPending {
				a.wgRetryPending = false
				a.wgMu.Unlock()
				continue
			}
			a.wgRetryActive = false
			a.wgMu.Unlock()
			return
		}
		log.Printf("restart wireguard-go gagal: %v, dicoba lagi dengan backoff", err)
	}
}

func (a *Agent) writeCRL(snapshot Snapshot) error {
	caCert, caKey, err := a.loadCA()
	if err != nil {
		return err
	}
	enabled := map[string]bool{}
	for _, peer := range snapshot.Peers {
		if peer.Enabled && peer.Protocol == "openvpn" {
			enabled[peer.Username] = true
		}
	}
	var revoked []x509.RevocationListEntry
	materialDir := a.path("materials")
	entries, _ := os.ReadDir(materialDir)
	for _, entry := range entries {
		data, err := os.ReadFile(filepath.Join(materialDir, entry.Name()))
		if err != nil {
			continue
		}
		var material Material
		if json.Unmarshal(data, &material) != nil || material.Username == "" || material.Serial == "" {
			continue
		}
		if enabled[material.Username] {
			continue
		}
		serial, ok := new(big.Int).SetString(material.Serial, 10)
		if !ok {
			continue
		}
		revoked = append(revoked, x509.RevocationListEntry{
			SerialNumber:   serial,
			RevocationTime: time.Now().Add(-time.Minute),
		})
	}
	number, err := rand.Int(rand.Reader, new(big.Int).Lsh(big.NewInt(1), 63))
	if err != nil {
		return err
	}
	der, err := x509.CreateRevocationList(rand.Reader, &x509.RevocationList{
		Number:                    number,
		ThisUpdate:                time.Now().Add(-time.Hour),
		NextUpdate:                time.Now().AddDate(1, 0, 0),
		RevokedCertificateEntries: revoked,
	}, caCert, caKey)
	if err != nil {
		return err
	}
	pem := "-----BEGIN X509 CRL-----\n" + encodeBase64Lines(der) + "-----END X509 CRL-----\n"
	return writeAtomic(a.path("crl.pem"), []byte(pem), 0644)
}

func encodeBase64Lines(data []byte) string {
	const alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/"
	var out strings.Builder
	for i := 0; i < len(data); i += 3 {
		var value uint32
		remaining := len(data) - i
		value = uint32(data[i]) << 16
		if remaining > 1 {
			value |= uint32(data[i+1]) << 8
		}
		if remaining > 2 {
			value |= uint32(data[i+2])
		}
		chars := []byte{
			alphabet[(value>>18)&63], alphabet[(value>>12)&63],
			alphabet[(value>>6)&63], alphabet[value&63],
		}
		if remaining == 1 {
			chars[2], chars[3] = '=', '='
		} else if remaining == 2 {
			chars[3] = '='
		}
		out.Write(chars)
		if (i/3+1)%16 == 0 {
			out.WriteByte('\n')
		}
	}
	if out.Len() == 0 || !strings.HasSuffix(out.String(), "\n") {
		out.WriteByte('\n')
	}
	return out.String()
}

func (a *Agent) applyRoutes(ctx context.Context, snapshot Snapshot) error {
	frozen := map[int]bool{}
	for _, allocation := range snapshot.Allocations {
		if !allocation.Active {
			frozen[allocation.AccountID] = true
		}
	}
	desired := map[string]bool{}
	for _, peer := range snapshot.Peers {
		if !peer.Enabled && !frozen[peer.AccountID] {
			_, _ = run(ctx, "ip", "route", "del", peer.Address+"/32")
			continue
		}
		iface := wgInterface
		if peer.Protocol == "openvpn" {
			iface = ovpnInterface
		}
		source := snapshot.HubIP
		if peer.Kind == "router" {
			source = snapshot.AppIP
		}
		if _, err := run(ctx, "ip", "route", "replace", peer.Address+"/32", "dev", iface, "src", source); err != nil {
			return err
		}
		desired[peer.Address] = true
	}
	for _, iface := range []string{wgInterface, ovpnInterface} {
		out, err := run(ctx, "ip", "route", "show", "dev", iface)
		if err != nil {
			continue
		}
		for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
			fields := strings.Fields(line)
			if len(fields) == 0 {
				continue
			}
			dest := strings.TrimSuffix(fields[0], "/32")
			if strings.HasPrefix(dest, "10.77.") && dest != snapshot.HubIP && dest != snapshot.AppIP && !desired[dest] && validIP(dest) {
				_, _ = run(ctx, "ip", "route", "del", dest+"/32", "dev", iface)
			}
		}
	}
	return nil
}

func formatNFTPortExpr(apiPort, winboxPort int) string {
	if apiPort == winboxPort {
		return fmt.Sprintf("tcp dport %d", apiPort)
	}
	return fmt.Sprintf("tcp dport { %d, %d }", apiPort, winboxPort)
}

func validCIDROrEmpty(cidr string) bool {
	if cidr == "" {
		return true
	}
	_, _, err := net.ParseCIDR(cidr)
	return err == nil
}

func validPortString(port string) bool {
	n, err := strconv.Atoi(port)
	return err == nil && n >= 1 && n <= 65535
}

func (a *Agent) baselineFirewallConfig() string {
	var b strings.Builder
	b.WriteString("add table inet mikhmon_vpn\n")
	b.WriteString("flush table inet mikhmon_vpn\n")
	b.WriteString("table inet mikhmon_vpn {\n")
	b.WriteString("  chain input {\n")
	b.WriteString("    type filter hook input priority 0; policy drop;\n")
	b.WriteString("    iif \"lo\" accept\n")
	b.WriteString("    ct state established,related accept\n")
	agentPort := "8797"
	if _, port, err := net.SplitHostPort(env("VPN_AGENT_LISTEN", "127.0.0.1:8797")); err == nil && validPortString(port) {
		agentPort = port
	}
	if a.allowCIDR != "" && validCIDROrEmpty(a.allowCIDR) {
		b.WriteString(fmt.Sprintf("    ip saddr %s tcp dport %s accept\n", a.allowCIDR, agentPort))
	}
	appPort := env("VPN_APP_PORT", "8080")
	appAllow := env("VPN_APP_ALLOW_CIDR", "127.0.0.1/32")
	if appAllow != "" && validCIDROrEmpty(appAllow) && validPortString(appPort) {
		b.WriteString(fmt.Sprintf("    ip saddr %s tcp dport %s accept\n", appAllow, appPort))
	}
	b.WriteString("  }\n")
	b.WriteString("  chain forward {\n")
	b.WriteString("    type filter hook forward priority 0; policy drop;\n")
	b.WriteString("  }\n")
	b.WriteString("}\n")
	return b.String()
}

func (a *Agent) applyBaselineFirewall(ctx context.Context) error {
	path := a.path("nftables-baseline.conf")
	if err := writeAtomic(path, []byte(a.baselineFirewallConfig()), 0600); err != nil {
		return err
	}
	if _, err := run(ctx, "nft", "-c", "-f", path); err != nil {
		return err
	}
	_, err := run(ctx, "nft", "-f", path)
	return err
}

func (a *Agent) firewallConfig(snapshot Snapshot) string {
	var b strings.Builder
	// add lalu flush lalu definisi tabel dalam satu berkas nft adalah
	// satu transaksi kernel. Tabel lama tidak pernah dihapus pada
	// perintah terpisah, jadi tidak ada jendela tanpa policy drop
	// antara hapus dan muat. Bila transaksi gagal, aturan lama tetap
	// berlaku utuh.
	b.WriteString("add table inet mikhmon_vpn\n")
	b.WriteString("flush table inet mikhmon_vpn\n")
	b.WriteString("table inet mikhmon_vpn {\n")
	b.WriteString("  chain input {\n")
	b.WriteString("    type filter hook input priority 0; policy drop;\n")
	b.WriteString("    iif \"lo\" accept\n")
	b.WriteString("    ct state established,related accept\n")
	b.WriteString(fmt.Sprintf("    udp dport %d accept\n", snapshot.WireGuardPort))
	b.WriteString(fmt.Sprintf("    tcp dport %d accept\n", snapshot.OpenVPNPort))
	agentPort := "8797"
	if _, port, err := net.SplitHostPort(env("VPN_AGENT_LISTEN", "127.0.0.1:8797")); err == nil && validPortString(port) {
		agentPort = port
	}
	if a.allowCIDR != "" && validCIDROrEmpty(a.allowCIDR) {
		b.WriteString(fmt.Sprintf("    ip saddr %s tcp dport %s accept\n", a.allowCIDR, agentPort))
	}
	appPort := env("VPN_APP_PORT", "8080")
	appAllow := env("VPN_APP_ALLOW_CIDR", "127.0.0.1/32")
	if appAllow != "" && validCIDROrEmpty(appAllow) && validPortString(appPort) {
		b.WriteString(fmt.Sprintf("    ip saddr %s tcp dport %s accept\n", appAllow, appPort))
	}
	b.WriteString("  }\n")
	b.WriteString("  chain forward {\n")
	b.WriteString("    type filter hook forward priority 0; policy drop;\n")
	for _, allocation := range snapshot.Allocations {
		if !allocation.Active {
			b.WriteString(fmt.Sprintf("    ip saddr { %s, %s } drop\n", allocation.RouterIP, allocation.OwnerIP))
			b.WriteString(fmt.Sprintf("    ip daddr { %s, %s } drop\n", allocation.RouterIP, allocation.OwnerIP))
		}
	}
	b.WriteString("    ct state established,related accept\n")
	allocations := map[int]Allocation{}
	for _, allocation := range snapshot.Allocations {
		allocations[allocation.AccountID] = allocation
	}
	enabled := map[string]bool{}
	for _, peer := range snapshot.Peers {
		enabled[fmt.Sprintf("%d:%s", peer.AccountID, peer.Kind)] = peer.Enabled
	}
	for _, allocation := range snapshot.Allocations {
		if !allocation.Active || !enabled[fmt.Sprintf("%d:router", allocation.AccountID)] {
			continue
		}
		// App dan god boleh ke API. God juga Winbox.
		ports := formatNFTPortExpr(allocation.APIPort, allocation.WinboxPort)
		b.WriteString(fmt.Sprintf("    ip saddr %s ip daddr %s tcp dport %d accept\n", snapshot.AppIP, allocation.RouterIP, allocation.APIPort))
		b.WriteString(fmt.Sprintf("    ip saddr %s ip daddr %s %s accept\n", snapshot.GodIP, allocation.RouterIP, ports))
		if allocation.Plan == "plus" && enabled[fmt.Sprintf("%d:owner", allocation.AccountID)] {
			b.WriteString(fmt.Sprintf("    ip saddr %s ip daddr %s %s accept\n", allocation.OwnerIP, allocation.RouterIP, ports))
		}
	}
	b.WriteString("  }\n")
	b.WriteString("  chain output {\n")
	b.WriteString("    type filter hook output priority 0; policy accept;\n")
	for _, allocation := range snapshot.Allocations {
		if !allocation.Active {
			b.WriteString(fmt.Sprintf("    ip daddr { %s, %s } drop\n", allocation.RouterIP, allocation.OwnerIP))
		}
	}
	b.WriteString("    ct state established,related accept\n")
	for _, allocation := range snapshot.Allocations {
		if !allocation.Active || !enabled[fmt.Sprintf("%d:router", allocation.AccountID)] {
			continue
		}
		// Aplikasi berbagi namespace hub. Tanpa aturan output, policy
		// forward tidak membatasi koneksi lokal app ke Winbox tenant.
		b.WriteString(fmt.Sprintf("    ip saddr %s ip daddr %s tcp dport %d accept\n", snapshot.AppIP, allocation.RouterIP, allocation.APIPort))
		b.WriteString(fmt.Sprintf("    ip daddr %s drop\n", allocation.RouterIP))
	}
	b.WriteString(fmt.Sprintf("    ip daddr %s drop\n", snapshot.Network))
	b.WriteString("  }\n")
	b.WriteString("}\n")
	return b.String()
}

func (a *Agent) applyFirewall(ctx context.Context, snapshot Snapshot, previous *Snapshot) error {
	path := a.path("nftables.conf")
	if err := writeAtomic(path, []byte(a.firewallConfig(snapshot)), 0600); err != nil {
		return err
	}
	if _, err := run(ctx, "nft", "-c", "-f", path); err != nil {
		return err
	}
	// Satu nft -f untuk seluruh penggantian tabel. Jangan tambah
	// delete table terpisah di sini, itu membuka jendela tanpa
	// policy drop yang sedang diperbaiki.
	if _, err := run(ctx, "nft", "-f", path); err != nil {
		return err
	}
	flushIPs := map[string]bool{}
	currentEnabled := map[string]bool{}
	for _, peer := range snapshot.Peers {
		if peer.Enabled {
			currentEnabled[peer.Address] = true
		} else {
			flushIPs[peer.Address] = true
		}
	}
	if previous != nil {
		for _, prevPeer := range previous.Peers {
			if !currentEnabled[prevPeer.Address] {
				flushIPs[prevPeer.Address] = true
			}
		}
		currentPorts := map[int]int{}
		for _, al := range snapshot.Allocations {
			currentPorts[al.AccountID] = al.APIPort
		}
		for _, prevAl := range previous.Allocations {
			if curPort, ok := currentPorts[prevAl.AccountID]; !ok || curPort != prevAl.APIPort {
				flushIPs[prevAl.RouterIP] = true
			}
		}
	}
	for ip := range flushIPs {
		if !validIP(ip) {
			continue
		}
		_, _ = run(ctx, "conntrack", "-D", "-s", ip)
		_, _ = run(ctx, "conntrack", "-D", "-d", ip)
	}
	return nil
}

func (a *Agent) killDisabledOpenVPNClients(snapshot Snapshot) {
	enabled := map[string]bool{}
	for _, peer := range snapshot.Peers {
		if peer.Enabled && peer.Protocol == "openvpn" {
			enabled[peer.Username] = true
		}
	}
	activeClients := a.openVPNClients()
	toKill := []string{}
	for username := range activeClients {
		if !enabled[username] && validOpenVPNUsername(username) {
			toKill = append(toKill, username)
		}
	}
	if len(toKill) == 0 {
		return
	}
	conn, err := net.DialTimeout("unix", a.path("openvpn-management.sock"), 2*time.Second)
	if err != nil {
		return
	}
	defer conn.Close()
	_ = conn.SetDeadline(time.Now().Add(3 * time.Second))
	buf := make([]byte, 1024)
	_, _ = conn.Read(buf)
	for _, username := range toKill {
		_, _ = conn.Write([]byte("kill " + username + "\n"))
		_, _ = conn.Read(buf)
	}
	_, _ = conn.Write([]byte("quit\n"))
}

func (a *Agent) peerStatuses(snapshot Snapshot) []map[string]any {
	handshakes := map[string]int64{}
	out, err := run(context.Background(), "wg", "show", wgInterface, "latest-handshakes")
	if err == nil {
		for _, line := range strings.Split(strings.TrimSpace(out), "\n") {
			parts := strings.Fields(line)
			if len(parts) == 2 {
				ts, _ := strconv.ParseInt(parts[1], 10, 64)
				handshakes[parts[0]] = ts
			}
		}
	}
	ovpnClients := a.openVPNClients()
	statuses := []map[string]any{}
	for _, peer := range snapshot.Peers {
		status := map[string]any{
			"account_id": peer.AccountID,
			"kind":       peer.Kind,
			"protocol":   peer.Protocol,
			"generation": peer.Generation,
			"enabled":    peer.Enabled,
		}
		if ts := handshakes[peer.PublicKey]; ts > 0 {
			status["last_handshake_at"] = time.Unix(ts, 0).UTC().Format(time.RFC3339)
		}
		if peer.Protocol == "openvpn" {
			// Nama umum sertifikat sama dengan username peer, jadi
			// baris status OpenVPN bisa dipetakan per tenant. Waktu
			// tersambung sesi berjalan dicatat aplikasi sebagai
			// handshake terakhir, sama seperti WireGuard.
			client, connected := ovpnClients[peer.Username]
			status["connected"] = connected
			if connected && !client.connectedSince.IsZero() {
				status["last_handshake_at"] = client.connectedSince.UTC().Format(time.RFC3339)
			}
		}
		statuses = append(statuses, status)
	}
	return statuses
}

type openVPNClient struct {
	connectedSince time.Time
	bytesReceived  int64
	bytesSent      int64
}

// openVPNClients membaca status file hanya bila proses generasi
// sekarang benar benar berjalan. Berkas status lama di volume
// persisten tidak boleh dilaporkan sebagai client yang tersambung
// sesudah proses mati atau container dibuat ulang.
func (a *Agent) openVPNClients() map[string]openVPNClient {
	a.ovpnMu.Lock()
	running := a.ovpn != nil && a.ovpn.running()
	a.ovpnMu.Unlock()
	if !running {
		return map[string]openVPNClient{}
	}
	data, err := os.ReadFile(a.path("openvpn-status.log"))
	if err != nil {
		return map[string]openVPNClient{}
	}
	return parseOpenVPNStatus(string(data))
}

func parseOpenVPNStatus(data string) map[string]openVPNClient {
	clients := map[string]openVPNClient{}
	inClientList := false
	for _, line := range strings.Split(data, "\n") {
		line = strings.TrimSpace(line)
		if strings.HasPrefix(line, "CLIENT_LIST,") {
			// status-version 2:
			// CLIENT_LIST,CommonName,RealAddress,VirtualAddress,
			// VirtualIPv6,BytesReceived,BytesSent,ConnectedSince,
			// ConnectedSinceEpoch,Username,...
			parts := strings.Split(line, ",")
			if len(parts) < 9 || parts[1] == "" {
				continue
			}
			client := openVPNClient{}
			client.bytesReceived, _ = strconv.ParseInt(parts[5], 10, 64)
			client.bytesSent, _ = strconv.ParseInt(parts[6], 10, 64)
			if epoch, err := strconv.ParseInt(parts[8], 10, 64); err == nil && epoch > 0 {
				client.connectedSince = time.Unix(epoch, 0).UTC()
			}
			clients[parts[1]] = client
			continue
		}
		switch line {
		case "OpenVPN CLIENT LIST":
			inClientList = true
			continue
		case "ROUTING TABLE":
			inClientList = false
			continue
		}
		if !inClientList || strings.HasPrefix(line, "Updated,") || strings.HasPrefix(line, "Common Name,") {
			continue
		}
		// status-version 1, masih diterima agar berkas status dari
		// proses lama tetap terbaca selama peralihan.
		parts := strings.Split(line, ",")
		if len(parts) < 5 || parts[0] == "" {
			continue
		}
		client := openVPNClient{}
		client.bytesReceived, _ = strconv.ParseInt(parts[2], 10, 64)
		client.bytesSent, _ = strconv.ParseInt(parts[3], 10, 64)
		if connected, err := time.ParseInLocation("2006-01-02 15:04:05", parts[4], time.UTC); err == nil {
			client.connectedSince = connected
		}
		clients[parts[0]] = client
	}
	return clients
}

var _ = hex.EncodeToString
