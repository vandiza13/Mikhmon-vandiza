package main

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"
)

type Allocation struct {
	AccountID  int    `json:"account_id"`
	Network    string `json:"network"`
	RouterIP   string `json:"router_ip"`
	OwnerIP    string `json:"owner_ip"`
	APIPort    int    `json:"api_port"`
	WinboxPort int    `json:"winbox_port"`
	Plan       string `json:"plan"`
	Active     bool   `json:"active"`
}

type Peer struct {
	AccountID       int    `json:"account_id"`
	Kind            string `json:"kind"`
	Protocol        string `json:"protocol"`
	Address         string `json:"address"`
	PublicKey       string `json:"public_key"`
	Username        string `json:"username"`
	CertFingerprint string `json:"cert_fingerprint"`
	Generation      int    `json:"generation"`
	Enabled         bool   `json:"enabled"`
}

type Snapshot struct {
	Version       int          `json:"version"`
	Network       string       `json:"network"`
	HubIP         string       `json:"hub_ip"`
	GodIP         string       `json:"god_ip"`
	AppIP         string       `json:"app_ip"`
	WireGuardPort int          `json:"wireguard_port"`
	OpenVPNPort   int          `json:"openvpn_port"`
	Allocations   []Allocation `json:"allocations"`
	Peers         []Peer       `json:"peers"`
}

type Material struct {
	PrivateKey      string `json:"private_key,omitempty"`
	PresharedKey    string `json:"preshared_key,omitempty"`
	PublicKey       string `json:"public_key,omitempty"`
	HubPublicKey    string `json:"hub_public_key,omitempty"`
	Username        string `json:"username,omitempty"`
	Password        string `json:"password,omitempty"`
	CAPEM           string `json:"ca_pem,omitempty"`
	CertPEM         string `json:"cert_pem,omitempty"`
	KeyPEM          string `json:"key_pem,omitempty"`
	CertFingerprint string `json:"cert_fingerprint,omitempty"`
	Serial          string `json:"serial,omitempty"`
}

type Agent struct {
	mu        sync.Mutex
	nonceMu   sync.Mutex
	stateDir  string
	token     string
	allowCIDR string
	allowNet  *net.IPNet
	nonces    map[string]time.Time
	// ovpnMu terpisah dari mu supaya healthcheck tidak ikut menunggu
	// apply yang bisa berjalan puluhan detik. mu tetap menyerialkan
	// semua apply dan restart OpenVPN.
	ovpnMu           sync.Mutex
	ovpn             *openVPNProcess
	ovpnDesired      *Snapshot
	ovpnRestarts     int
	ovpnRetryActive  bool
	ovpnRetryPending bool
	ovpnDesiredHash  string
	// wgMu menjaga proses wireguard-go cadangan. Kernel WireGuard
	// tidak punya proses, jadi wgUserspace hanya benar bila fallback
	// userspace yang dipakai dan prosesnya wajib disupervisi.
	wgMu           sync.Mutex
	wg             *openVPNProcess
	wgDesired      bool
	wgUserspace    bool
	wgRestarts     int
	wgRetryActive  bool
	wgRetryPending bool
	// retryStop hanya dipakai test untuk menghentikan loop retry.
	retryStop chan struct{}
}

func env(name, fallback string) string {
	if v := os.Getenv(name); v != "" {
		return v
	}
	return fallback
}

func main() {
	log.SetFlags(log.LstdFlags | log.LUTC)
	if len(os.Args) > 1 && os.Args[1] == "verify-auth" {
		if err := verifyAuth(); err != nil {
			log.Printf("verify-auth gagal: %v", err)
			os.Exit(1)
		}
		return
	}
	token := os.Getenv("VPN_AGENT_TOKEN")
	if len(token) < 32 {
		log.Fatal("VPN_AGENT_TOKEN minimal 32 karakter")
	}
	allowCIDR := env("VPN_AGENT_ALLOW_CIDR", "127.0.0.1/32")
	_, allowNet, err := net.ParseCIDR(allowCIDR)
	if err != nil {
		log.Fatalf("VPN_AGENT_ALLOW_CIDR tidak valid: %v", err)
	}
	agent := &Agent{
		stateDir:  env("VPN_AGENT_STATE", "/var/lib/mikhmon-vpn"),
		token:     token,
		allowCIDR: allowCIDR,
		allowNet:  allowNet,
		nonces:    map[string]time.Time{},
	}
	if err := os.MkdirAll(agent.stateDir, 0700); err != nil {
		log.Fatal(err)
	}
	if err := agent.ensureKeys(); err != nil {
		log.Fatal(err)
	}
	if snapshot, err := agent.loadSnapshot("desired.json"); err == nil {
		if err := agent.applySnapshot(snapshot, false); err != nil {
			log.Printf("apply state awal gagal: %v", err)
		}
	} else {
		ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		if fwErr := agent.applyBaselineFirewall(ctx); fwErr != nil {
			log.Printf("apply firewall dasar awal gagal: %v", fwErr)
		}
		cancel()
	}
	mux := http.NewServeMux()
	mux.HandleFunc("/healthz", agent.health)
	mux.HandleFunc("/v1/apply", agent.authenticated(agent.handleApply))
	mux.HandleFunc("/v1/provision", agent.authenticated(agent.handleProvision))
	mux.HandleFunc("/v1/status", agent.authenticated(agent.handleStatus))
	mux.HandleFunc("/v1/rollback", agent.authenticated(agent.handleRollback))
	listen := env("VPN_AGENT_LISTEN", "127.0.0.1:8797")
	server := &http.Server{
		Addr:              listen,
		Handler:           mux,
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       15 * time.Second,
		WriteTimeout:      40 * time.Second,
		IdleTimeout:       60 * time.Second,
	}
	certFile := os.Getenv("VPN_AGENT_TLS_CERT")
	keyFile := os.Getenv("VPN_AGENT_TLS_KEY")
	log.Printf("agent VPN mendengar %s", listen)
	if certFile != "" && keyFile != "" {
		err = server.ListenAndServeTLS(certFile, keyFile)
	} else {
		err = server.ListenAndServe()
	}
	if err != nil && !errors.Is(err, http.ErrServerClosed) {
		log.Fatal(err)
	}
}

func (a *Agent) remoteAllowed(r *http.Request) bool {
	if a.allowNet == nil && a.allowCIDR == "" {
		return true
	}
	allowNet := a.allowNet
	if allowNet == nil {
		var err error
		_, allowNet, err = net.ParseCIDR(a.allowCIDR)
		if err != nil {
			return false
		}
	}
	host, _, err := net.SplitHostPort(r.RemoteAddr)
	if err != nil {
		host = r.RemoteAddr
	}
	ip := net.ParseIP(strings.Trim(host, "[]"))
	if ip == nil {
		return false
	}
	return allowNet.Contains(ip)
}

func (a *Agent) health(w http.ResponseWriter, r *http.Request) {
	if !a.remoteAllowed(r) {
		http.Error(w, "forbidden", http.StatusForbidden)
		return
	}
	// Agent yang proses OpenVPN-nya mati tidak sehat, walau HTTP masih
	// menjawab. Sebelum snapshot pertama diterapkan OpenVPN memang
	// belum diinginkan, jadi health tetap ok agar app dan worker bisa
	// mulai dan mengirim snapshot pertama itu.
	openVPN := a.openVPNStatus()
	wireGuard := a.wireGuardStatus()
	ok := true
	if desired, _ := openVPN["desired"].(bool); desired {
		if running, _ := openVPN["running"].(bool); !running {
			ok = false
		}
	}
	// wireguard-go cadangan yang mati berarti interface WireGuard
	// hilang walau HTTP agent masih menjawab, jadi tidak sehat.
	if desired, _ := wireGuard["desired"].(bool); desired {
		if userspace, _ := wireGuard["userspace"].(bool); userspace {
			if running, _ := wireGuard["running"].(bool); !running {
				ok = false
			}
		}
	}
	body, _ := json.Marshal(map[string]any{"ok": ok, "openvpn": openVPN, "wireguard": wireGuard})
	w.Header().Set("Content-Type", "application/json")
	if !ok {
		w.WriteHeader(http.StatusServiceUnavailable)
	}
	_, _ = w.Write(body)
}

type handler func(http.ResponseWriter, *http.Request, []byte, string)

func (a *Agent) authenticated(next handler) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		if !a.remoteAllowed(r) {
			a.respond(w, http.StatusForbidden, map[string]any{"ok": false, "error": "sumber tidak diizinkan"}, "")
			return
		}
		if r.Method != http.MethodPost {
			a.respond(w, http.StatusMethodNotAllowed, map[string]any{"ok": false, "error": "method tidak diizinkan"}, "")
			return
		}
		body, err := io.ReadAll(io.LimitReader(r.Body, 2<<20))
		if err != nil {
			a.respond(w, http.StatusBadRequest, map[string]any{"ok": false, "error": "body tidak valid"}, "")
			return
		}
		timestamp := r.Header.Get("X-Mikhmon-Timestamp")
		nonce := r.Header.Get("X-Mikhmon-Nonce")
		signature := r.Header.Get("X-Mikhmon-Signature")
		ts, err := strconv.ParseInt(timestamp, 10, 64)
		if err != nil || time.Since(time.Unix(ts, 0)) > 2*time.Minute || time.Until(time.Unix(ts, 0)) > 2*time.Minute || len(nonce) < 16 || len(nonce) > 128 {
			a.respond(w, http.StatusUnauthorized, map[string]any{"ok": false, "error": "tanda tangan kedaluwarsa"}, "")
			return
		}
		mac := hmac.New(sha256.New, []byte(a.token))
		mac.Write([]byte(r.Method + "\n" + r.URL.Path + "\n" + timestamp + "\n" + nonce + "\n"))
		mac.Write(body)
		expected := hex.EncodeToString(mac.Sum(nil))
		if subtle.ConstantTimeCompare([]byte(expected), []byte(strings.ToLower(signature))) != 1 {
			a.respond(w, http.StatusUnauthorized, map[string]any{"ok": false, "error": "tanda tangan tidak valid"}, "")
			return
		}
		a.nonceMu.Lock()
		if a.nonces == nil {
			a.nonces = map[string]time.Time{}
		}
		for key, seen := range a.nonces {
			if time.Since(seen) > 5*time.Minute {
				delete(a.nonces, key)
			}
		}
		if _, exists := a.nonces[nonce]; exists {
			a.nonceMu.Unlock()
			a.respond(w, http.StatusUnauthorized, map[string]any{"ok": false, "error": "nonce sudah dipakai"}, "")
			return
		}
		if len(a.nonces) >= 10000 {
			a.nonceMu.Unlock()
			a.respond(w, http.StatusTooManyRequests, map[string]any{"ok": false, "error": "kapasitas nonce penuh"}, "")
			return
		}
		a.nonces[nonce] = time.Now()
		a.nonceMu.Unlock()
		next(w, r, body, nonce)
	}
}

func (a *Agent) respond(w http.ResponseWriter, status int, payload map[string]any, nonce string) {
	body, _ := json.Marshal(payload)
	mac := hmac.New(sha256.New, []byte(a.token))
	if nonce != "" {
		mac.Write([]byte(nonce + "\n" + strconv.Itoa(status) + "\n"))
	}
	mac.Write(body)
	w.Header().Set("Content-Type", "application/json")
	w.Header().Set("X-Mikhmon-Signature", hex.EncodeToString(mac.Sum(nil)))
	w.WriteHeader(status)
	_, _ = w.Write(body)
}

func (a *Agent) baseResponse(snapshot Snapshot) map[string]any {
	hubPublic, _ := a.hubPublicKey()
	return map[string]any{
		"ok":              true,
		"applied_version": snapshot.Version,
		"hub_public_key":  hubPublic,
		"ca_fingerprint":  a.caFingerprint(),
	}
}

func (a *Agent) handleApply(w http.ResponseWriter, r *http.Request, body []byte, nonce string) {
	var req struct {
		Snapshot Snapshot `json:"snapshot"`
	}
	if err := json.Unmarshal(body, &req); err != nil {
		a.respond(w, http.StatusBadRequest, map[string]any{"ok": false, "error": "snapshot tidak valid"}, nonce)
		return
	}
	a.mu.Lock()
	defer a.mu.Unlock()
	if err := a.applySnapshot(req.Snapshot, true); err != nil {
		a.respond(w, http.StatusInternalServerError, map[string]any{"ok": false, "error": err.Error()}, nonce)
		return
	}
	a.respond(w, http.StatusOK, a.baseResponse(req.Snapshot), nonce)
}

func validateProvisionPeer(peer Peer, snapshot Snapshot) error {
	if !validIP(peer.Address) || peer.Generation < 1 {
		return fmt.Errorf("peer provision tidak valid")
	}
	if peer.Protocol != "wireguard" && peer.Protocol != "openvpn" {
		return fmt.Errorf("protokol peer provision tidak dikenal")
	}
	if peer.Kind == "god" {
		if os.Getenv("VPN_AGENT_ALLOW_GOD_PROVISION") != "1" {
			return fmt.Errorf("provision kunci privat god di agent tidak diizinkan")
		}
		if peer.AccountID != 0 || peer.Address != snapshot.GodIP || peer.Protocol != "wireguard" {
			return fmt.Errorf("peer god provision tidak valid")
		}
		return nil
	}
	if peer.Kind != "router" && peer.Kind != "owner" {
		return fmt.Errorf("jenis peer provision tidak dikenal")
	}
	if peer.AccountID <= 0 {
		return fmt.Errorf("account_id peer provision tidak valid")
	}
	if peer.Kind == "owner" && peer.Protocol != "wireguard" {
		return fmt.Errorf("peer owner wajib WireGuard")
	}
	return nil
}

func (a *Agent) handleProvision(w http.ResponseWriter, r *http.Request, body []byte, nonce string) {
	var req struct {
		Snapshot Snapshot `json:"snapshot"`
		Peer     Peer     `json:"peer"`
	}
	if err := json.Unmarshal(body, &req); err != nil {
		a.respond(w, http.StatusBadRequest, map[string]any{"ok": false, "error": "permintaan provision tidak valid"}, nonce)
		return
	}
	if err := validateProvisionPeer(req.Peer, req.Snapshot); err != nil {
		a.respond(w, http.StatusBadRequest, map[string]any{"ok": false, "error": err.Error()}, nonce)
		return
	}
	a.mu.Lock()
	defer a.mu.Unlock()
	material, err := a.loadOrCreateMaterial(req.Peer)
	if err != nil {
		a.respond(w, http.StatusInternalServerError, map[string]any{"ok": false, "error": err.Error()}, nonce)
		return
	}
	peer := req.Peer
	peer.PublicKey = material.PublicKey
	peer.Username = material.Username
	peer.CertFingerprint = material.CertFingerprint
	peer.Enabled = true
	snapshot := req.Snapshot
	replaced := false
	for i := range snapshot.Peers {
		if snapshot.Peers[i].AccountID == peer.AccountID && snapshot.Peers[i].Kind == peer.Kind {
			snapshot.Peers[i] = peer
			replaced = true
		}
	}
	if !replaced {
		snapshot.Peers = append(snapshot.Peers, peer)
	}
	for i := range snapshot.Allocations {
		if snapshot.Allocations[i].AccountID == peer.AccountID {
			snapshot.Allocations[i].Active = true
		}
	}
	if err := a.applySnapshot(snapshot, true); err != nil {
		a.respond(w, http.StatusInternalServerError, map[string]any{"ok": false, "error": err.Error()}, nonce)
		return
	}
	response := a.baseResponse(snapshot)
	response["material"] = material
	response["peer"] = peer
	a.respond(w, http.StatusOK, response, nonce)
}

func (a *Agent) handleStatus(w http.ResponseWriter, r *http.Request, body []byte, nonce string) {
	a.mu.Lock()
	defer a.mu.Unlock()
	snapshot, err := a.loadSnapshot("desired.json")
	if err != nil {
		snapshot = Snapshot{Version: 0}
	}
	response := a.baseResponse(snapshot)
	response["peers"] = a.peerStatuses(snapshot)
	response["openvpn"] = a.openVPNStatus()
	response["wireguard"] = a.wireGuardStatus()
	a.respond(w, http.StatusOK, response, nonce)
}

func (a *Agent) handleRollback(w http.ResponseWriter, r *http.Request, body []byte, nonce string) {
	a.mu.Lock()
	defer a.mu.Unlock()
	previous, err := a.loadSnapshot("previous.json")
	if err != nil {
		a.respond(w, http.StatusConflict, map[string]any{"ok": false, "error": "tidak ada snapshot rollback"}, nonce)
		return
	}
	current, currentErr := a.loadSnapshot("desired.json")
	if err := a.applySnapshot(previous, false); err != nil {
		a.respond(w, http.StatusInternalServerError, map[string]any{"ok": false, "error": err.Error()}, nonce)
		return
	}
	_ = a.saveSnapshot("desired.json", previous)
	if currentErr == nil {
		_ = a.saveSnapshot("previous.json", current)
	}
	a.respond(w, http.StatusOK, a.baseResponse(previous), nonce)
}

var safeUsernamePattern = regexp.MustCompile(`^mikhmon-[0-9]+-(router|owner)-[0-9]+$`)

func (a *Agent) loadSnapshot(name string) (Snapshot, error) {
	var snapshot Snapshot
	data, err := os.ReadFile(filepath.Join(a.stateDir, name))
	if err != nil {
		return snapshot, err
	}
	err = json.Unmarshal(data, &snapshot)
	return snapshot, err
}

func (a *Agent) saveSnapshot(name string, snapshot Snapshot) error {
	data, err := json.MarshalIndent(snapshot, "", "  ")
	if err != nil {
		return err
	}
	return writeAtomic(filepath.Join(a.stateDir, name), append(data, '\n'), 0600)
}

func writeAtomic(path string, data []byte, mode os.FileMode) error {
	if err := os.MkdirAll(filepath.Dir(path), 0700); err != nil {
		return err
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, data, mode); err != nil {
		return err
	}
	if err := os.Chmod(tmp, mode); err != nil {
		return err
	}
	return os.Rename(tmp, path)
}

func run(ctx context.Context, name string, args ...string) (string, error) {
	cmd := exec.CommandContext(ctx, name, args...)
	var stdout, stderr bytes.Buffer
	cmd.Stdout = &stdout
	cmd.Stderr = &stderr
	if err := cmd.Run(); err != nil {
		return stdout.String(), fmt.Errorf("%s %s: %w: %s", name, strings.Join(args, " "), err, strings.TrimSpace(stderr.String()))
	}
	return stdout.String(), nil
}

func runInput(ctx context.Context, input, name string, args ...string) (string, error) {
	cmd := exec.CommandContext(ctx, name, args...)
	cmd.Stdin = strings.NewReader(input)
	var stdout, stderr bytes.Buffer
	cmd.Stdout = &stdout
	cmd.Stderr = &stderr
	if err := cmd.Run(); err != nil {
		return stdout.String(), fmt.Errorf("%s %s: %w: %s", name, strings.Join(args, " "), err, strings.TrimSpace(stderr.String()))
	}
	return stdout.String(), nil
}

func randomHex(bytes int) string {
	buf := make([]byte, bytes)
	_, _ = rand.Read(buf)
	return hex.EncodeToString(buf)
}

func validIP(value string) bool {
	ip := net.ParseIP(value)
	return ip != nil && ip.To4() != nil
}

func sortSnapshot(snapshot *Snapshot) {
	sort.Slice(snapshot.Allocations, func(i, j int) bool {
		return snapshot.Allocations[i].AccountID < snapshot.Allocations[j].AccountID
	})
	sort.Slice(snapshot.Peers, func(i, j int) bool {
		if snapshot.Peers[i].AccountID != snapshot.Peers[j].AccountID {
			return snapshot.Peers[i].AccountID < snapshot.Peers[j].AccountID
		}
		return snapshot.Peers[i].Kind < snapshot.Peers[j].Kind
	})
}
