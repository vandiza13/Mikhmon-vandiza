package main

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"crypto/x509"
	"encoding/hex"
	"encoding/json"
	"fmt"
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
		if peer.Enabled && peer.Protocol == "wireguard" && len(peer.PublicKey) != 44 {
			return fmt.Errorf("kunci publik WireGuard tidak valid")
		}
		if peer.Enabled && peer.Protocol == "openvpn" && peer.Username == "" {
			return fmt.Errorf("username OpenVPN kosong")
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
	if err := a.applySnapshotInternal(snapshot); err != nil {
		if previousErr == nil {
			_ = a.applySnapshotInternal(previous)
		}
		return err
	}
	if recordPrevious && previousErr == nil && previous.Version != snapshot.Version {
		_ = a.saveSnapshot("previous.json", previous)
	}
	return a.saveSnapshot("desired.json", snapshot)
}

func (a *Agent) applySnapshotInternal(snapshot Snapshot) error {
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
	defer cancel()
	if err := a.ensureBaseNetwork(ctx, snapshot); err != nil {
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
	if err := a.applyFirewall(ctx, snapshot); err != nil {
		return err
	}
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
	for _, address := range []string{snapshot.HubIP + "/32", snapshot.AppIP + "/32"} {
		if !commandOK(ctx, "ip", "addr", "show", "dev", "lo", "to", address) {
			// ip addr show mengembalikan sukses walau kosong, jadi add yang
			// gagal karena sudah ada sengaja diabaikan di bawah.
		}
		_, _ = run(ctx, "ip", "addr", "add", address, "dev", "lo")
	}
	if !commandOK(ctx, "ip", "link", "show", wgInterface) {
		if _, err := run(ctx, "ip", "link", "add", wgInterface, "type", "wireguard"); err != nil {
			// Kernel lab atau VPS tertentu tidak punya modul WireGuard.
			// wireguard-go memberi interface TUN yang sama untuk wg syncconf.
			cmd := exec.Command("wireguard-go", wgInterface)
			cmd.Stdout = os.Stdout
			cmd.Stderr = os.Stderr
			if startErr := cmd.Start(); startErr != nil {
				return err
			}
			for i := 0; i < 50 && !commandOK(ctx, "ip", "link", "show", wgInterface); i++ {
				time.Sleep(100 * time.Millisecond)
			}
			if !commandOK(ctx, "ip", "link", "show", wgInterface) {
				return err
			}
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
route 10.77.0.0 255.255.0.0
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
status %s 5
verb 3
`, snapshot.OpenVPNPort, ovpnInterface, snapshot.HubIP,
		a.path("ccd"), a.path("ca.crt"), a.path("server.crt"), a.path("server.key"),
		a.path("crl.pem"), os.Args[0], a.stateDir,
		a.path("openvpn-management.sock"), a.path("openvpn-status.log"))
}

func (a *Agent) applyOpenVPN(ctx context.Context, snapshot Snapshot) error {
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
		content := fmt.Sprintf("ifconfig-push %s 255.255.0.0\niroute %s 255.255.255.255\n", peer.Address, peer.Address)
		if err := writeAtomic(filepath.Join(ccdDir, username), []byte(content), 0600); err != nil {
			return err
		}
	}
	if err := a.writeCRL(snapshot); err != nil {
		return err
	}
	config := a.openVPNConfig(snapshot)
	configPath := a.path("openvpn.conf")
	if err := writeAtomic(configPath, []byte(config), 0600); err != nil {
		return err
	}
	ccdHash := hashDirectory(ccdDir)
	hash := fmt.Sprintf("%x", sha256.Sum256([]byte(config+ccdHash)))
	if a.ovpnCmd != nil && a.ovpnCmd.Process != nil && a.ovpnHash == hash {
		return nil
	}
	if a.ovpnCmd != nil && a.ovpnCmd.Process != nil {
		_ = a.ovpnCmd.Process.Signal(os.Interrupt)
		done := make(chan struct{})
		go func() {
			_ = a.ovpnCmd.Wait()
			close(done)
		}()
		select {
		case <-done:
		case <-time.After(5 * time.Second):
			_ = a.ovpnCmd.Process.Kill()
			<-done
		}
	}
	_ = os.Remove(a.path("openvpn-management.sock"))
	cmd := exec.Command("openvpn", "--config", configPath)
	cmd.Stdout = os.Stdout
	cmd.Stderr = os.Stderr
	cmd.Env = append(os.Environ(), "VPN_AGENT_STATE="+a.stateDir)
	if err := cmd.Start(); err != nil {
		return err
	}
	a.ovpnCmd = cmd
	a.ovpnHash = hash
	for i := 0; i < 50; i++ {
		if commandOK(ctx, "ip", "link", "show", ovpnInterface) {
			_, _ = run(ctx, "ip", "addr", "replace", snapshot.HubIP+"/32", "dev", ovpnInterface)
			_, _ = run(ctx, "ip", "link", "set", ovpnInterface, "up")
			return nil
		}
		time.Sleep(100 * time.Millisecond)
	}
	return fmt.Errorf("interface OpenVPN tidak muncul")
}

func hashDirectory(dir string) string {
	entries, _ := os.ReadDir(dir)
	var names []string
	for _, entry := range entries {
		names = append(names, entry.Name())
	}
	// Nama file cukup untuk mendeteksi tambah atau hapus peer. Isi file
	// ditentukan alamat peer yang ikut snapshot.
	return strings.Join(names, ",")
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
	}
	return nil
}

func (a *Agent) firewallConfig(snapshot Snapshot) string {
	var b strings.Builder
	b.WriteString("table inet mikhmon_vpn {\n")
	b.WriteString("  chain input {\n")
	b.WriteString("    type filter hook input priority 0; policy drop;\n")
	b.WriteString("    iif \"lo\" accept\n")
	b.WriteString("    ct state established,related accept\n")
	b.WriteString(fmt.Sprintf("    udp dport %d accept\n", snapshot.WireGuardPort))
	b.WriteString(fmt.Sprintf("    tcp dport %d accept\n", snapshot.OpenVPNPort))
	agentPort := "8797"
	if _, port, err := net.SplitHostPort(env("VPN_AGENT_LISTEN", "127.0.0.1:8797")); err == nil {
		agentPort = port
	}
	if a.allowCIDR != "" {
		b.WriteString(fmt.Sprintf("    ip saddr %s tcp dport %s accept\n", a.allowCIDR, agentPort))
	}
	appPort := env("VPN_APP_PORT", "8080")
	appAllow := env("VPN_APP_ALLOW_CIDR", "127.0.0.1/32")
	if appAllow != "" && appPort != "" {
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
		b.WriteString(fmt.Sprintf("    ip saddr %s ip daddr %s tcp dport %d accept\n", snapshot.AppIP, allocation.RouterIP, allocation.APIPort))
		b.WriteString(fmt.Sprintf("    ip saddr %s ip daddr %s tcp dport { %d, %d } accept\n", snapshot.GodIP, allocation.RouterIP, allocation.APIPort, allocation.WinboxPort))
		if allocation.Plan == "plus" && enabled[fmt.Sprintf("%d:owner", allocation.AccountID)] {
			b.WriteString(fmt.Sprintf("    ip saddr %s ip daddr %s tcp dport { %d, %d } accept\n", allocation.OwnerIP, allocation.RouterIP, allocation.APIPort, allocation.WinboxPort))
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
		if !allocation.Active {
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

func (a *Agent) applyFirewall(ctx context.Context, snapshot Snapshot) error {
	path := a.path("nftables.conf")
	if err := writeAtomic(path, []byte(a.firewallConfig(snapshot)), 0600); err != nil {
		return err
	}
	if _, err := run(ctx, "nft", "-c", "-f", path); err != nil {
		return err
	}
	_, _ = run(ctx, "nft", "delete", "table", "inet", "mikhmon_vpn")
	if _, err := run(ctx, "nft", "-f", path); err != nil {
		return err
	}
	for _, peer := range snapshot.Peers {
		if !peer.Enabled {
			_, _ = run(ctx, "conntrack", "-D", "-s", peer.Address)
			_, _ = run(ctx, "conntrack", "-D", "-d", peer.Address)
		}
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
	materialDir := a.path("materials")
	entries, _ := os.ReadDir(materialDir)
	for _, entry := range entries {
		data, err := os.ReadFile(filepath.Join(materialDir, entry.Name()))
		if err != nil {
			continue
		}
		var material Material
		if json.Unmarshal(data, &material) != nil || material.Username == "" || enabled[material.Username] {
			continue
		}
		conn, err := net.DialTimeout("unix", a.path("openvpn-management.sock"), time.Second)
		if err != nil {
			continue
		}
		_, _ = conn.Write([]byte("kill " + material.Username + "\n"))
		_ = conn.Close()
	}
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
	var statuses []map[string]any
	for _, peer := range snapshot.Peers {
		status := map[string]any{
			"account_id": peer.AccountID,
			"kind":       peer.Kind,
			"generation": peer.Generation,
			"enabled":    peer.Enabled,
		}
		if ts := handshakes[peer.PublicKey]; ts > 0 {
			status["last_handshake_at"] = time.Unix(ts, 0).UTC().Format(time.RFC3339)
		}
		statuses = append(statuses, status)
	}
	return statuses
}

var _ = hex.EncodeToString
