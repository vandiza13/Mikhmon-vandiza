package main

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"
)

func testWGKey(seed byte) string {
	return base64.StdEncoding.EncodeToString(bytes.Repeat([]byte{seed}, 32))
}

func testSnapshot() Snapshot {
	return Snapshot{
		Version: 1, Network: "10.77.0.0/16", HubIP: "10.77.0.1", GodIP: "10.77.0.2", AppIP: "10.77.0.3",
		WireGuardPort: 51820, OpenVPNPort: 1195,
		Allocations: []Allocation{
			{AccountID: 1, Network: "10.77.0.8/29", RouterIP: "10.77.0.9", OwnerIP: "10.77.0.10", APIPort: 1011, WinboxPort: 8291, Plan: "plus", Active: true},
			{AccountID: 2, Network: "10.77.0.16/29", RouterIP: "10.77.0.17", OwnerIP: "10.77.0.18", APIPort: 8728, WinboxPort: 8291, Plan: "standar", Active: true},
		},
		Peers: []Peer{
			{AccountID: 0, Kind: "god", Protocol: "wireguard", Address: "10.77.0.2", PublicKey: testWGKey(1), Generation: 1, Enabled: true},
			{AccountID: 1, Kind: "router", Protocol: "wireguard", Address: "10.77.0.9", PublicKey: testWGKey(2), Generation: 1, Enabled: true},
			{AccountID: 1, Kind: "owner", Protocol: "wireguard", Address: "10.77.0.10", PublicKey: testWGKey(3), Generation: 1, Enabled: true},
			{AccountID: 2, Kind: "router", Protocol: "openvpn", Address: "10.77.0.17", Username: "mikhmon-2-router-1", Generation: 1, Enabled: true},
		},
	}
}

func TestValidateSnapshot(t *testing.T) {
	if err := validateSnapshot(testSnapshot()); err != nil {
		t.Fatal(err)
	}
	bad := testSnapshot()
	bad.Peers[1].Address = "10.77.0.17"
	if err := validateSnapshot(bad); err == nil {
		t.Fatal("alamat router tenant lain harus ditolak")
	}
}

func TestFirewallPolicy(t *testing.T) {
	agent := &Agent{allowCIDR: "127.0.0.1/32"}
	config := agent.firewallConfig(testSnapshot())
	for _, want := range []string{
		"policy drop",
		"ip saddr 10.77.0.3 ip daddr 10.77.0.9 tcp dport 1011 accept",
		"ip saddr 10.77.0.2 ip daddr 10.77.0.9 tcp dport { 1011, 8291 } accept",
		"ip saddr 10.77.0.10 ip daddr 10.77.0.9 tcp dport { 1011, 8291 } accept",
		"ip saddr 10.77.0.3 ip daddr 10.77.0.17 tcp dport 8728 accept",
	} {
		if !strings.Contains(config, want) {
			t.Fatalf("aturan hilang: %s\n%s", want, config)
		}
	}
	for _, forbidden := range []string{
		"ip saddr 10.77.0.9 ip daddr 10.77.0.17",
		"ip saddr 10.77.0.17 ip daddr 10.77.0.9",
		"ip saddr 10.77.0.10 ip daddr 10.77.0.17",
		"ip saddr 10.77.0.3 ip daddr 10.77.0.9 tcp dport { 1011, 8291 }",
	} {
		if strings.Contains(config, forbidden) {
			t.Fatalf("aturan terlarang ada: %s", forbidden)
		}
	}
}

func TestFirewallAtomicReplace(t *testing.T) {
	agent := &Agent{allowCIDR: "127.0.0.1/32"}
	config := agent.firewallConfig(testSnapshot())
	// Penggantian tabel harus satu transaksi nft: add, flush, lalu
	// definisi, tanpa delete terpisah yang membuka jendela tanpa
	// policy drop.
	wantPrefix := "add table inet mikhmon_vpn\nflush table inet mikhmon_vpn\ntable inet mikhmon_vpn {\n"
	if !strings.HasPrefix(config, wantPrefix) {
		t.Fatalf("awalan firewall tidak atomik:\n%s", config)
	}
	if strings.Contains(config, "delete table") {
		t.Fatal("konfigurasi firewall tidak boleh menghapus tabel")
	}
	if strings.Count(config, "policy drop") < 2 {
		t.Fatal("input dan forward wajib policy drop")
	}
}

func TestOpenVPNConfigHashOnlyServerConfig(t *testing.T) {
	agent := &Agent{stateDir: "/tmp/mikhmon-vpn-test", allowCIDR: "127.0.0.1/32"}
	snapshot := testSnapshot()
	config := agent.openVPNConfig(snapshot)
	// Username tenant ada di CCD dan CRL, bukan konfigurasi server,
	// jadi perubahan satu tenant tidak mengubah hash dan tidak
	// me-restart OpenVPN semua tenant.
	if strings.Contains(config, "mikhmon-2-router-1") {
		t.Fatal("konfigurasi server tidak boleh memuat username tenant")
	}
	if openVPNConfigHash(config) != openVPNConfigHash(agent.openVPNConfig(snapshot)) {
		t.Fatal("hash konfigurasi sama harus sama")
	}
	snapshot.OpenVPNPort = 1196
	if openVPNConfigHash(config) == openVPNConfigHash(agent.openVPNConfig(snapshot)) {
		t.Fatal("perubahan port server harus mengubah hash")
	}
}

func TestOpenVPNRestartDelayBackoff(t *testing.T) {
	if openVPNRestartDelay(1) != 2*time.Second {
		t.Fatal("restart pertama menunggu 2 detik")
	}
	if openVPNRestartDelay(3) != 8*time.Second {
		t.Fatal("backoff harus naik")
	}
	if openVPNRestartDelay(100) != 30*time.Second {
		t.Fatal("backoff wajib dibatasi 30 detik")
	}
}

func TestParseOpenVPNStatusV2(t *testing.T) {
	data := "TITLE,OpenVPN 2.6\n" +
		"TIME,2027-01-01 22:00:00,1798840800\n" +
		"HEADER,CLIENT_LIST,Common Name,Real Address,Virtual Address,Virtual IPv6 Address,Bytes Received,Bytes Sent,Connected Since,Connected Since (time_t),Username,Client ID,Peer ID,Data Channel Cipher\n" +
		"CLIENT_LIST,mikhmon-2-router-1,203.0.113.9:51194,10.77.0.17,,12345,6789,2027-01-01 21:59:00,1798840740,mikhmon-2-router-1,1,0,AES-256-CBC\n" +
		"ROUTING_TABLE,10.77.0.17,mikhmon-2-router-1,203.0.113.9:51194,2027-01-01 22:00:00,1798840800\n" +
		"END\n"
	clients := parseOpenVPNStatus(data)
	client, ok := clients["mikhmon-2-router-1"]
	if !ok {
		t.Fatalf("client OpenVPN tidak terbaca: %#v", clients)
	}
	if client.connectedSince.Unix() != 1798840740 || client.bytesReceived != 12345 || client.bytesSent != 6789 {
		t.Fatalf("status client salah: %#v", client)
	}
}

func TestParseOpenVPNStatusV1(t *testing.T) {
	data := "OpenVPN CLIENT LIST\n" +
		"Updated,2027-01-01 22:00:00\n" +
		"Common Name,Real Address,Bytes Received,Bytes Sent,Connected Since\n" +
		"mikhmon-2-router-1,203.0.113.9:51194,111,222,2027-01-01 21:59:00\n" +
		"ROUTING TABLE\n" +
		"Virtual Address,Common Name,Real Address,Last Ref\n" +
		"10.77.0.17,mikhmon-2-router-1,203.0.113.9:51194,2027-01-01 22:00:00\n" +
		"END\n"
	clients := parseOpenVPNStatus(data)
	if clients["mikhmon-2-router-1"].connectedSince.Format("2006-01-02 15:04:05") != "2027-01-01 21:59:00" {
		t.Fatalf("status v1 salah: %#v", clients)
	}
}

func TestPeerStatusesOpenVPNHandshake(t *testing.T) {
	dir := t.TempDir()
	status := "CLIENT_LIST,mikhmon-2-router-1,203.0.113.9:51194,10.77.0.17,,1,2,2027-01-01 21:59:00,1798840740,mikhmon-2-router-1,1,0,AES-256-CBC\nEND\n"
	if err := os.WriteFile(filepath.Join(dir, "openvpn-status.log"), []byte(status), 0600); err != nil {
		t.Fatal(err)
	}
	agent := &Agent{
		stateDir: dir,
		ovpn:     &openVPNProcess{done: make(chan struct{}), startedAt: time.Now()},
	}
	var found map[string]any
	for _, peer := range agent.peerStatuses(testSnapshot()) {
		if peer["protocol"] == "openvpn" {
			found = peer
		}
	}
	if found == nil || found["connected"] != true {
		t.Fatalf("peer OpenVPN harus tersambung: %#v", found)
	}
	want := time.Unix(1798840740, 0).UTC().Format(time.RFC3339)
	if found["last_handshake_at"] != want {
		t.Fatalf("handshake OpenVPN salah: %v mau %s", found["last_handshake_at"], want)
	}
	// Berkas status basi tidak boleh dilaporkan sesudah proses mati.
	close(agent.ovpn.done)
	for _, peer := range agent.peerStatuses(testSnapshot()) {
		if peer["protocol"] == "openvpn" && peer["connected"] != false {
			t.Fatal("client basi tetap dilaporkan tersambung")
		}
	}
}

func TestHealthOpenVPN(t *testing.T) {
	// Belum ada snapshot: sehat, app bisa mengirim snapshot pertama.
	agent := &Agent{}
	recorder := httptest.NewRecorder()
	agent.health(recorder, httptest.NewRequest(http.MethodGet, "/healthz", nil))
	if recorder.Code != http.StatusOK {
		t.Fatalf("health awal harus 200, dapat %d", recorder.Code)
	}
	// Snapshot sudah diinginkan tetapi proses mati: tidak sehat.
	snapshot := testSnapshot()
	done := make(chan struct{})
	close(done)
	agent = &Agent{
		ovpnDesired: &snapshot,
		ovpn:        &openVPNProcess{done: done, startedAt: time.Now()},
	}
	recorder = httptest.NewRecorder()
	agent.health(recorder, httptest.NewRequest(http.MethodGet, "/healthz", nil))
	if recorder.Code != http.StatusServiceUnavailable {
		t.Fatalf("health OpenVPN mati harus 503, dapat %d", recorder.Code)
	}
	// Snapshot diinginkan tetapi proses belum pernah jalan, misalnya
	// apply gagal sebelum OpenVPN: tetap tidak sehat.
	agent.ovpn = nil
	recorder = httptest.NewRecorder()
	agent.health(recorder, httptest.NewRequest(http.MethodGet, "/healthz", nil))
	if recorder.Code != http.StatusServiceUnavailable {
		t.Fatalf("health OpenVPN belum jalan harus 503, dapat %d", recorder.Code)
	}
	// Proses berjalan: sehat lagi.
	agent.ovpn = &openVPNProcess{done: make(chan struct{}), startedAt: time.Now()}
	recorder = httptest.NewRecorder()
	agent.health(recorder, httptest.NewRequest(http.MethodGet, "/healthz", nil))
	if recorder.Code != http.StatusOK {
		t.Fatalf("health OpenVPN jalan harus 200, dapat %d", recorder.Code)
	}
}

func TestOpenVPNConfigStatusVersion2TanpaRoute(t *testing.T) {
	agent := &Agent{stateDir: "/tmp/mikhmon-vpn-test", allowCIDR: "127.0.0.1/32"}
	config := agent.openVPNConfig(testSnapshot())
	if !strings.Contains(config, "status-version 2\n") {
		t.Fatalf("config OpenVPN wajib status-version 2:\n%s", config)
	}
	for _, line := range strings.Split(config, "\n") {
		if strings.HasPrefix(line, "route ") {
			t.Fatalf("baris route yang gagal parse masih ada: %s", line)
		}
	}
}

func TestHealthWireGuardGoMati(t *testing.T) {
	snapshot := testSnapshot()
	agent := &Agent{
		ovpnDesired: &snapshot,
		ovpn:        &openVPNProcess{done: make(chan struct{}), startedAt: time.Now()},
		wgDesired:   true,
		wgUserspace: true,
	}
	recorder := httptest.NewRecorder()
	agent.health(recorder, httptest.NewRequest(http.MethodGet, "/healthz", nil))
	if recorder.Code != http.StatusServiceUnavailable {
		t.Fatalf("health wireguard-go mati harus 503, dapat %d", recorder.Code)
	}
	agent.wg = &openVPNProcess{done: make(chan struct{}), startedAt: time.Now()}
	recorder = httptest.NewRecorder()
	agent.health(recorder, httptest.NewRequest(http.MethodGet, "/healthz", nil))
	if recorder.Code != http.StatusOK {
		t.Fatalf("health wireguard-go jalan harus 200, dapat %d", recorder.Code)
	}
	if !strings.Contains(recorder.Body.String(), `"wireguard"`) {
		t.Fatalf("health wajib memuat status wireguard: %s", recorder.Body.String())
	}
	// Kernel WireGuard tanpa proses userspace tidak menuntut proses.
	agent.wg = nil
	agent.wgUserspace = false
	recorder = httptest.NewRecorder()
	agent.health(recorder, httptest.NewRequest(http.MethodGet, "/healthz", nil))
	if recorder.Code != http.StatusOK {
		t.Fatalf("health kernel WireGuard harus 200, dapat %d", recorder.Code)
	}
}

func TestOpenVPNRestartGagalSebelumProsesMenjadwalkanRetry(t *testing.T) {
	// State kosong membuat writeCRL gagal sebelum proses OpenVPN
	// tercipta. Kegagalan seperti ini wajib menjadwalkan loop retry
	// backoff, bukan berhenti tanpa monitor.
	agent := &Agent{
		stateDir:  t.TempDir(),
		allowCIDR: "127.0.0.1/32",
		retryStop: make(chan struct{}),
	}
	snapshot := testSnapshot()
	agent.ovpnDesired = &snapshot
	if err := agent.applyOpenVPN(context.Background(), snapshot); err == nil {
		t.Fatal("apply tanpa CA harus gagal")
	}
	agent.ovpnMu.Lock()
	active := agent.ovpnRetryActive
	agent.ovpnMu.Unlock()
	if !active {
		t.Fatal("kegagalan sebelum proses mulai wajib menjadwalkan retry")
	}
	close(agent.retryStop)
	deadline := time.Now().Add(5 * time.Second)
	for time.Now().Before(deadline) {
		agent.ovpnMu.Lock()
		active = agent.ovpnRetryActive
		agent.ovpnMu.Unlock()
		if !active {
			return
		}
		time.Sleep(20 * time.Millisecond)
	}
	t.Fatal("loop retry tidak berhenti sesudah retryStop ditutup")
}

func TestSecurityHardeningAuditV0148(t *testing.T) {
	// C1: Path traversal pada peer.Username ditolak validateSnapshot.
	badUser := testSnapshot()
	badUser.Peers[3].Username = "../openvpn.conf"
	if err := validateSnapshot(badUser); err == nil {
		t.Fatal("username path traversal harus ditolak")
	}

	// C1: peer.Kind tidak valid ditolak sebelum loadOrCreateMaterial.
	if err := validateProvisionPeer(Peer{
		AccountID: 1, Kind: "../../etc", Protocol: "openvpn", Address: "10.77.0.9", Generation: 1,
	}, testSnapshot()); err == nil {
		t.Fatal("peer.Kind path traversal harus ditolak")
	}
	if err := validateProvisionPeer(Peer{
		AccountID: 0, Kind: "god", Protocol: "wireguard", Address: "10.77.0.2", Generation: 1,
	}, testSnapshot()); err == nil {
		t.Fatal("provision god tanpa VPN_AGENT_ALLOW_GOD_PROVISION=1 harus ditolak")
	}

	// H2: PublicKey tidak valid pada peer frozen tetap ditolak.
	badFrozen := testSnapshot()
	badFrozen.Peers[1].Enabled = false
	badFrozen.Peers[1].PublicKey = "bad\nAllowedIPs = 0.0.0.0/0"
	if err := validateSnapshot(badFrozen); err == nil {
		t.Fatal("public key korup pada peer frozen harus ditolak")
	}
	zeroKey := testSnapshot()
	zeroKey.Peers[0].PublicKey = strings.Repeat("A", 43) + "="
	if err := validateSnapshot(zeroKey); err == nil {
		t.Fatal("public key all-zero harus ditolak")
	}

	// H1: api_port == winbox_port tidak menghasilkan set duplikat { 8291, 8291 }.
	samePort := testSnapshot()
	samePort.Allocations[0].APIPort = 8291
	samePort.Allocations[0].WinboxPort = 8291
	agent := &Agent{allowCIDR: "127.0.0.1/32"}
	fw := agent.firewallConfig(samePort)
	if strings.Contains(fw, "{ 8291, 8291 }") {
		t.Fatalf("nftables tidak boleh memuat set port duplikat:\n%s", fw)
	}
	if !strings.Contains(fw, "ip saddr 10.77.0.2 ip daddr 10.77.0.9 tcp dport 8291 accept") {
		t.Fatalf("aturan port tunggal 8291 tidak ditemukan:\n%s", fw)
	}

	// H12: allowCIDR ditegakkan di middleware HTTP & HMAC mengikat method+path+response nonce.
	_, allowNet, _ := net.ParseCIDR("127.0.0.1/32")
	secAgent := &Agent{
		stateDir:  t.TempDir(),
		token:     strings.Repeat("t", 32),
		allowCIDR: "127.0.0.1/32",
		allowNet:  allowNet,
		nonces:    map[string]time.Time{},
	}
	handler := secAgent.authenticated(secAgent.handleStatus)

	// IP luar CIDR ditolak 403.
	reqForeign := httptest.NewRequest(http.MethodPost, "/v1/status", strings.NewReader(`{}`))
	reqForeign.RemoteAddr = "198.51.100.5:44444"
	recForeign := httptest.NewRecorder()
	handler(recForeign, reqForeign)
	if recForeign.Code != http.StatusForbidden {
		t.Fatalf("IP di luar allowCIDR harus 403, dapat %d", recForeign.Code)
	}

	// Tanda tangan untuk /v1/status tidak boleh dipakai pada /v1/rollback.
	ts := strconv.FormatInt(time.Now().Unix(), 10)
	nonce := "0123456789abcdef0123456789abcdef"
	body := []byte(`{}`)
	mac := hmac.New(sha256.New, []byte(secAgent.token))
	mac.Write([]byte("POST\n/v1/status\n" + ts + "\n" + nonce + "\n"))
	mac.Write(body)
	sig := hex.EncodeToString(mac.Sum(nil))

	reqReplay := httptest.NewRequest(http.MethodPost, "/v1/rollback", bytes.NewReader(body))
	reqReplay.RemoteAddr = "127.0.0.1:44444"
	reqReplay.Header.Set("X-Mikhmon-Timestamp", ts)
	reqReplay.Header.Set("X-Mikhmon-Nonce", nonce)
	reqReplay.Header.Set("X-Mikhmon-Signature", sig)
	recReplay := httptest.NewRecorder()
	secAgent.authenticated(secAgent.handleRollback)(recReplay, reqReplay)
	if recReplay.Code != http.StatusUnauthorized {
		t.Fatalf("replay signature lintas path harus 401, dapat %d", recReplay.Code)
	}

	// Request valid ke /v1/status diterima dan response signature mengikat nonce + status.
	reqOk := httptest.NewRequest(http.MethodPost, "/v1/status", bytes.NewReader(body))
	reqOk.RemoteAddr = "127.0.0.1:44444"
	reqOk.Header.Set("X-Mikhmon-Timestamp", ts)
	reqOk.Header.Set("X-Mikhmon-Nonce", nonce)
	reqOk.Header.Set("X-Mikhmon-Signature", sig)
	recOk := httptest.NewRecorder()
	handler(recOk, reqOk)
	if recOk.Code != http.StatusOK {
		t.Fatalf("request valid harus 200, dapat %d: %s", recOk.Code, recOk.Body.String())
	}
	wantRespMac := hmac.New(sha256.New, []byte(secAgent.token))
	wantRespMac.Write([]byte(nonce + "\n200\n"))
	wantRespMac.Write(recOk.Body.Bytes())
	if recOk.Header().Get("X-Mikhmon-Signature") != hex.EncodeToString(wantRespMac.Sum(nil)) {
		t.Fatal("signature respons harus mengikat nonce dan status HTTP")
	}
	var decoded map[string]any
	if err := json.Unmarshal(recOk.Body.Bytes(), &decoded); err != nil || decoded["ok"] != true {
		t.Fatalf("respons status tidak valid: %s", recOk.Body.String())
	}
}

func TestMaterialTersimpanTanpaSecretDibuatUlangLengkap(t *testing.T) {
	agent := &Agent{stateDir: t.TempDir()}
	// Tanpa binary wg di mesin test: kunci publik hub dummy 44
	// karakter dan CA dibuat langsung, material OpenVPN tidak
	// membutuhkan wg sama sekali.
	if err := os.WriteFile(agent.path("hub.pub"), []byte(testWGKey(9)+"\n"), 0644); err != nil {
		t.Fatal(err)
	}
	if err := agent.createCAAndServer(); err != nil {
		t.Fatal(err)
	}
	peer := Peer{AccountID: 7, Kind: "router", Protocol: "openvpn", Address: "10.77.0.57", Generation: 3, Enabled: true}
	first, err := agent.loadOrCreateMaterial(peer)
	if err != nil {
		t.Fatal(err)
	}
	if !materialComplete(first, "openvpn") {
		t.Fatal("material pertama harus lengkap")
	}
	stored, err := os.ReadFile(agent.path(materialPath(peer)))
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(stored), first.Password) || strings.Contains(string(stored), "PRIVATE KEY") {
		t.Fatal("material tersimpan tidak boleh memuat password atau private key klien")
	}
	second, err := agent.loadOrCreateMaterial(peer)
	if err != nil {
		t.Fatal(err)
	}
	if !materialComplete(second, "openvpn") {
		t.Fatal("provision ulang generation sama harus mengembalikan material lengkap, bukan metadata saja")
	}
}
