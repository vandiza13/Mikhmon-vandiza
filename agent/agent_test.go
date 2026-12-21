package main

import (
	"strings"
	"testing"
)

func testSnapshot() Snapshot {
	return Snapshot{
		Version: 1, Network: "10.77.0.0/16", HubIP: "10.77.0.1", GodIP: "10.77.0.2", AppIP: "10.77.0.3",
		WireGuardPort: 51820, OpenVPNPort: 1195,
		Allocations: []Allocation{
			{AccountID: 1, Network: "10.77.0.8/29", RouterIP: "10.77.0.9", OwnerIP: "10.77.0.10", APIPort: 1011, WinboxPort: 8291, Plan: "plus", Active: true},
			{AccountID: 2, Network: "10.77.0.16/29", RouterIP: "10.77.0.17", OwnerIP: "10.77.0.18", APIPort: 8728, WinboxPort: 8291, Plan: "standar", Active: true},
		},
		Peers: []Peer{
			{AccountID: 0, Kind: "god", Protocol: "wireguard", Address: "10.77.0.2", PublicKey: strings.Repeat("A", 43) + "=", Generation: 1, Enabled: true},
			{AccountID: 1, Kind: "router", Protocol: "wireguard", Address: "10.77.0.9", PublicKey: strings.Repeat("B", 43) + "=", Generation: 1, Enabled: true},
			{AccountID: 1, Kind: "owner", Protocol: "wireguard", Address: "10.77.0.10", PublicKey: strings.Repeat("C", 43) + "=", Generation: 1, Enabled: true},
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
