package main

import (
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/sha256"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"math/big"
	"net"
	"os"
	"path/filepath"
	"strings"
	"time"
)

func (a *Agent) path(name string) string { return filepath.Join(a.stateDir, name) }

func (a *Agent) ensureKeys() error {
	if _, err := os.Stat(a.path("hub.key")); os.IsNotExist(err) {
		private, err := run(context.Background(), "wg", "genkey")
		if err != nil {
			return err
		}
		if err := writeAtomic(a.path("hub.key"), []byte(strings.TrimSpace(private)+"\n"), 0600); err != nil {
			return err
		}
	}
	if _, err := a.hubPublicKey(); err != nil {
		return err
	}
	if _, err := os.Stat(a.path("ca.crt")); os.IsNotExist(err) {
		if err := a.createCAAndServer(); err != nil {
			return err
		}
	}
	return nil
}

func (a *Agent) hubPublicKey() (string, error) {
	if data, err := os.ReadFile(a.path("hub.pub")); err == nil && len(strings.TrimSpace(string(data))) == 44 {
		return strings.TrimSpace(string(data)), nil
	}
	private, err := os.ReadFile(a.path("hub.key"))
	if err != nil {
		return "", err
	}
	public, err := runInput(context.Background(), strings.TrimSpace(string(private))+"\n", "wg", "pubkey")
	if err != nil {
		return "", err
	}
	public = strings.TrimSpace(public)
	if err := writeAtomic(a.path("hub.pub"), []byte(public+"\n"), 0644); err != nil {
		return "", err
	}
	return public, nil
}

func serialNumber() (*big.Int, error) {
	limit := new(big.Int).Lsh(big.NewInt(1), 120)
	return rand.Int(rand.Reader, limit)
}

func certPEM(der []byte) string {
	return string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der}))
}

func keyPEM(key *ecdsa.PrivateKey) (string, error) {
	der, err := x509.MarshalECPrivateKey(key)
	if err != nil {
		return "", err
	}
	return string(pem.EncodeToMemory(&pem.Block{Type: "EC PRIVATE KEY", Bytes: der})), nil
}

func (a *Agent) createCAAndServer() error {
	caKey, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return err
	}
	caSerial, err := serialNumber()
	if err != nil {
		return err
	}
	now := time.Now().Add(-time.Hour)
	caTemplate := &x509.Certificate{
		SerialNumber:          caSerial,
		Subject:               pkix.Name{CommonName: "Vandiza Mikhmon VPN CA", Organization: []string{"Vandiza Tech"}},
		NotBefore:             now,
		NotAfter:              now.AddDate(10, 0, 0),
		IsCA:                  true,
		KeyUsage:              x509.KeyUsageCertSign | x509.KeyUsageCRLSign,
		BasicConstraintsValid: true,
		MaxPathLenZero:        true,
	}
	caDER, err := x509.CreateCertificate(rand.Reader, caTemplate, caTemplate, &caKey.PublicKey, caKey)
	if err != nil {
		return err
	}
	caCert, err := x509.ParseCertificate(caDER)
	if err != nil {
		return err
	}
	caKeyPEM, err := keyPEM(caKey)
	if err != nil {
		return err
	}
	if err := writeAtomic(a.path("ca.crt"), []byte(certPEM(caDER)), 0644); err != nil {
		return err
	}
	if err := writeAtomic(a.path("ca.key"), []byte(caKeyPEM), 0600); err != nil {
		return err
	}
	serverKey, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return err
	}
	serverSerial, err := serialNumber()
	if err != nil {
		return err
	}
	serverTemplate := &x509.Certificate{
		SerialNumber: serverSerial,
		Subject:      pkix.Name{CommonName: "mikhmon-vpn-hub", Organization: []string{"Vandiza Tech"}},
		NotBefore:    now,
		NotAfter:     now.AddDate(2, 0, 0),
		KeyUsage:     x509.KeyUsageDigitalSignature | x509.KeyUsageKeyEncipherment,
		ExtKeyUsage:  []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
		DNSNames:     []string{"mikhmon-vpn-hub", env("VPN_ENDPOINT", "vpn.mikhmon.vandiza.com")},
		IPAddresses:  []net.IP{net.ParseIP("10.77.0.1")},
	}
	serverDER, err := x509.CreateCertificate(rand.Reader, serverTemplate, caCert, &serverKey.PublicKey, caKey)
	if err != nil {
		return err
	}
	serverKeyPEM, err := keyPEM(serverKey)
	if err != nil {
		return err
	}
	if err := writeAtomic(a.path("server.crt"), []byte(certPEM(serverDER)), 0644); err != nil {
		return err
	}
	return writeAtomic(a.path("server.key"), []byte(serverKeyPEM), 0600)
}

func (a *Agent) loadCA() (*x509.Certificate, *ecdsa.PrivateKey, error) {
	caData, err := os.ReadFile(a.path("ca.crt"))
	if err != nil {
		return nil, nil, err
	}
	caBlock, _ := pem.Decode(caData)
	if caBlock == nil {
		return nil, nil, fmt.Errorf("CA tidak valid")
	}
	caCert, err := x509.ParseCertificate(caBlock.Bytes)
	if err != nil {
		return nil, nil, err
	}
	keyData, err := os.ReadFile(a.path("ca.key"))
	if err != nil {
		return nil, nil, err
	}
	keyBlock, _ := pem.Decode(keyData)
	if keyBlock == nil {
		return nil, nil, fmt.Errorf("kunci CA tidak valid")
	}
	caKey, err := x509.ParseECPrivateKey(keyBlock.Bytes)
	return caCert, caKey, err
}

func fingerprintDER(der []byte) string {
	sum := sha256.Sum256(der)
	return hex.EncodeToString(sum[:])
}

func (a *Agent) caFingerprint() string {
	data, err := os.ReadFile(a.path("ca.crt"))
	if err != nil {
		return ""
	}
	block, _ := pem.Decode(data)
	if block == nil {
		return ""
	}
	return fingerprintDER(block.Bytes)
}

func materialPath(peer Peer) string {
	return fmt.Sprintf("materials/%d-%s-%d.json", peer.AccountID, peer.Kind, peer.Generation)
}

func materialComplete(material Material, protocol string) bool {
	if protocol == "wireguard" {
		return material.PrivateKey != "" && material.PresharedKey != "" &&
			material.PublicKey != "" && material.HubPublicKey != ""
	}
	if protocol == "openvpn" {
		return material.Username != "" && material.Password != "" &&
			material.CAPEM != "" && material.CertPEM != "" && material.KeyPEM != ""
	}
	return false
}

func (a *Agent) loadOrCreateMaterial(peer Peer) (Material, error) {
	if peer.Kind != "router" && peer.Kind != "owner" && peer.Kind != "god" {
		return Material{}, fmt.Errorf("jenis peer tidak dikenal")
	}
	if peer.Generation < 1 || (peer.Kind != "god" && peer.AccountID <= 0) {
		return Material{}, fmt.Errorf("identitas peer tidak valid")
	}
	relPath := materialPath(peer)
	path := a.path(relPath)
	materialsDir := filepath.Clean(a.path("materials"))
	if filepath.Dir(filepath.Clean(path)) != materialsDir {
		return Material{}, fmt.Errorf("jalur material tidak valid")
	}
	if data, err := os.ReadFile(path); err == nil {
		var material Material
		if err := json.Unmarshal(data, &material); err == nil && materialComplete(material, peer.Protocol) {
			return material, nil
		}
		// Material tersimpan hanya metadata hub, private key dan
		// password klien sengaja tidak ada di disk. Provision ulang
		// generation yang sama, misalnya sesudah aplikasi gagal
		// menyimpan respons pertama, wajib membuat material baru
		// yang lengkap. Mengembalikan metadata saja akan mengaktifkan
		// peer tanpa secret yang bisa dipakai tenant.
	}
	var material Material
	var err error
	if peer.Protocol == "wireguard" {
		material, err = a.createWireGuardMaterial()
	} else if peer.Protocol == "openvpn" {
		material, err = a.createOpenVPNMaterial(peer)
	} else {
		err = fmt.Errorf("protokol tidak dikenal")
	}
	if err != nil {
		return material, err
	}
	// Hanya metadata yang dibutuhkan hub (PSK, public key, username, serial,
	// sidik sertifikat) yang disimpan di disk agent. Private key dan password
	// klien dikembalikan sekali ke aplikasi lalu tidak disimpan di disk agent.
	stored := Material{
		PresharedKey:    material.PresharedKey,
		PublicKey:       material.PublicKey,
		HubPublicKey:    material.HubPublicKey,
		Username:        material.Username,
		CertFingerprint: material.CertFingerprint,
		Serial:          material.Serial,
	}
	data, err := json.Marshal(stored)
	if err != nil {
		return material, err
	}
	if err := writeAtomic(path, data, 0600); err != nil {
		return material, err
	}
	return material, nil
}

func (a *Agent) createWireGuardMaterial() (Material, error) {
	private, err := run(context.Background(), "wg", "genkey")
	if err != nil {
		return Material{}, err
	}
	private = strings.TrimSpace(private)
	public, err := runInput(context.Background(), private+"\n", "wg", "pubkey")
	if err != nil {
		return Material{}, err
	}
	preshared, err := run(context.Background(), "wg", "genpsk")
	if err != nil {
		return Material{}, err
	}
	hubPublic, err := a.hubPublicKey()
	if err != nil {
		return Material{}, err
	}
	return Material{
		PrivateKey:   private,
		PresharedKey: strings.TrimSpace(preshared),
		PublicKey:    strings.TrimSpace(public),
		HubPublicKey: hubPublic,
	}, nil
}

func (a *Agent) createOpenVPNMaterial(peer Peer) (Material, error) {
	caCert, caKey, err := a.loadCA()
	if err != nil {
		return Material{}, err
	}
	username := fmt.Sprintf("mikhmon-%d-%s-%d", peer.AccountID, peer.Kind, peer.Generation)
	clientKey, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return Material{}, err
	}
	serial, err := serialNumber()
	if err != nil {
		return Material{}, err
	}
	now := time.Now().Add(-time.Hour)
	template := &x509.Certificate{
		SerialNumber: serial,
		Subject:      pkix.Name{CommonName: username, Organization: []string{"Vandiza Mikhmon Tenant"}},
		NotBefore:    now,
		NotAfter:     now.AddDate(2, 0, 0),
		KeyUsage:     x509.KeyUsageDigitalSignature,
		ExtKeyUsage:  []x509.ExtKeyUsage{x509.ExtKeyUsageClientAuth},
	}
	der, err := x509.CreateCertificate(rand.Reader, template, caCert, &clientKey.PublicKey, caKey)
	if err != nil {
		return Material{}, err
	}
	clientKeyPEM, err := keyPEM(clientKey)
	if err != nil {
		return Material{}, err
	}
	caPEM, err := os.ReadFile(a.path("ca.crt"))
	if err != nil {
		return Material{}, err
	}
	password := randomHex(24)
	if err := a.saveAuth(username, password); err != nil {
		return Material{}, err
	}
	return Material{
		Username:        username,
		Password:        password,
		CAPEM:           string(caPEM),
		CertPEM:         certPEM(der),
		KeyPEM:          clientKeyPEM,
		CertFingerprint: fingerprintDER(der),
		Serial:          serial.String(),
	}, nil
}

type authRecord struct {
	Salt string `json:"salt"`
	Hash string `json:"hash"`
}

func (a *Agent) loadAuth() map[string]authRecord {
	records := map[string]authRecord{}
	data, err := os.ReadFile(a.path("auth.json"))
	if err == nil {
		_ = json.Unmarshal(data, &records)
	}
	return records
}

func (a *Agent) saveAuth(username, password string) error {
	records := a.loadAuth()
	salt := randomHex(16)
	sum := sha256.Sum256([]byte(salt + "\n" + password))
	records[username] = authRecord{Salt: salt, Hash: hex.EncodeToString(sum[:])}
	data, err := json.Marshal(records)
	if err != nil {
		return err
	}
	return writeAtomic(a.path("auth.json"), data, 0600)
}

func (a *Agent) pruneRevokedAuth(snapshot Snapshot) {
	active := map[string]bool{}
	for _, peer := range snapshot.Peers {
		if peer.Protocol == "openvpn" && peer.Username != "" {
			active[peer.Username] = true
		}
	}
	records := a.loadAuth()
	changed := false
	for username := range records {
		if !active[username] {
			delete(records, username)
			changed = true
		}
	}
	if !changed {
		return
	}
	if data, err := json.Marshal(records); err == nil {
		_ = writeAtomic(a.path("auth.json"), data, 0600)
	}
}

func verifyAuth() error {
	stateDir := env("VPN_AGENT_STATE", "/var/lib/mikhmon-vpn")
	username := os.Getenv("username")
	password := os.Getenv("password")
	commonName := os.Getenv("common_name")
	if username == "" || password == "" {
		return fmt.Errorf("kredensial kosong")
	}
	if commonName != "" && commonName != username {
		return fmt.Errorf("common_name sertifikat tidak cocok dengan username")
	}
	agent := &Agent{stateDir: stateDir}
	record, ok := agent.loadAuth()[username]
	if !ok {
		return fmt.Errorf("pengguna tidak dikenal")
	}
	sum := sha256.Sum256([]byte(record.Salt + "\n" + password))
	if subtleCompare(hex.EncodeToString(sum[:]), record.Hash) != 1 {
		return fmt.Errorf("kata sandi salah")
	}
	return nil
}

func subtleCompare(a, b string) int {
	if len(a) != len(b) {
		return 0
	}
	result := 0
	for i := range a {
		result |= int(a[i] ^ b[i])
	}
	if result == 0 {
		return 1
	}
	return 0
}
