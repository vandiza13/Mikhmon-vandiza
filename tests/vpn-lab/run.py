#!/usr/bin/env python3
import hashlib
import hmac
import json
import os
import secrets
import subprocess
import sys
import time

ROOT = os.path.dirname(os.path.abspath(__file__))
TOKEN = "lab-token-mikhmon-vpn-0123456789abcdef"
passed = []
failed = []

def run(args, check=True, input_text=None):
    result = subprocess.run(args, cwd=ROOT, text=True, input=input_text,
                            stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    if check and result.returncode != 0:
        raise RuntimeError(f"{' '.join(args)}\n{result.stdout}")
    return result

def compose(*args, check=True, input_text=None):
    return run(["docker", "compose", *args], check=check, input_text=input_text)

def exec_service(service, command, check=True):
    return compose("exec", "-T", service, "sh", "-lc", command, check=check)

def check(name, condition, detail=""):
    if condition:
        passed.append(name)
        print("LULUS", name, flush=True)
    else:
        failed.append(name)
        print("GAGAL", name, detail)

def agent(path, payload):
    body = json.dumps(payload, separators=(",", ":")).encode()
    timestamp = str(int(time.time()))
    nonce = secrets.token_hex(16)
    signature = hmac.new(TOKEN.encode(),
                         b"POST\n" + path.encode() + b"\n" + timestamp.encode() + b"\n" + nonce.encode() + b"\n" + body,
                         hashlib.sha256).hexdigest()
    script = (
        "curl -sS -X POST http://127.0.0.1:8797" + path +
        " -H 'Content-Type: application/json'"
        f" -H 'X-Mikhmon-Timestamp: {timestamp}'"
        f" -H 'X-Mikhmon-Nonce: {nonce}'"
        f" -H 'X-Mikhmon-Signature: {signature}'"
        " --data-binary @-"
    )
    result = run(["docker", "compose", "exec", "-T", "hub", "sh", "-lc", script],
                 check=False, input_text=body.decode())
    if result.returncode != 0:
        raise RuntimeError(f"agent {path} gagal\n{result.stdout}")
    decoded = json.loads(result.stdout)
    if not decoded.get("ok"):
        raise RuntimeError(f"agent {path} gagal: {decoded}")
    return decoded

def snapshot(version, active_a=True, owner_enabled=True, router_a_peer=None, god_peer=None):
    peers = []
    if god_peer:
        peers.append(god_peer)
    if router_a_peer:
        peers.append(router_a_peer)
    return {
        "version": version,
        "network": "10.77.0.0/16",
        "hub_ip": "10.77.0.1",
        "god_ip": "10.77.0.2",
        "app_ip": "10.77.0.3",
        "wireguard_port": 51820,
        "openvpn_port": 1195,
        "allocations": [
            {"account_id": 1, "network": "10.77.0.8/29", "router_ip": "10.77.0.9",
             "owner_ip": "10.77.0.10", "api_port": 1011, "winbox_port": 8291,
             "plan": "plus", "active": active_a},
            {"account_id": 2, "network": "10.77.0.16/29", "router_ip": "10.77.0.17",
             "owner_ip": "10.77.0.18", "api_port": 8728, "winbox_port": 8291,
             "plan": "standar", "active": True},
        ],
        "peers": peers,
    }

def provision(version, peer, base):
    return agent("/v1/provision", {"snapshot": base, "peer": peer})

def hub_ip():
    result = exec_service("hub", "hostname -i | awk '{print $1}'")
    return result.stdout.strip().splitlines()[-1]

def configure_wg(service, material, address, allowed):
    endpoint = hub_ip()
    config = f"""[Interface]
PrivateKey = {material['private_key']}
Address = {address}/32
[Peer]
PublicKey = {material['hub_public_key']}
PresharedKey = {material['preshared_key']}
Endpoint = {endpoint}:51820
AllowedIPs = {allowed}
PersistentKeepalive = 5
"""
    run(["docker", "compose", "exec", "-T", service, "sh", "-lc",
         "mkdir -p /etc/wireguard && cat > /etc/wireguard/wg0.conf && chmod 600 /etc/wireguard/wg0.conf"],
        input_text=config)
    exec_service(service, "WG_QUICK_USERSPACE_IMPLEMENTATION=wireguard-go wg-quick down wg0 >/dev/null 2>&1 || true; WG_QUICK_USERSPACE_IMPLEMENTATION=wireguard-go wg-quick up wg0")

def configure_ovpn(service, material):
    endpoint = hub_ip()
    config = f"""client
dev tun
proto tcp-client
remote {endpoint} 1195
resolv-retry infinite
nobind
persist-key
persist-tun
remote-cert-tls server
auth SHA1
cipher AES-256-CBC
data-ciphers AES-256-CBC:AES-128-CBC
auth-user-pass /etc/openvpn/auth.txt
route 10.77.0.0 255.255.0.0
verb 3
<ca>
{material['ca_pem'].strip()}
</ca>
<cert>
{material['cert_pem'].strip()}
</cert>
<key>
{material['key_pem'].strip()}
</key>
"""
    run(["docker", "compose", "exec", "-T", service, "sh", "-lc",
         "mkdir -p /etc/openvpn && cat > /etc/openvpn/client.conf && chmod 600 /etc/openvpn/client.conf"],
        input_text=config)
    run(["docker", "compose", "exec", "-T", service, "sh", "-lc",
         "cat > /etc/openvpn/auth.txt && chmod 600 /etc/openvpn/auth.txt"],
        input_text=material["username"] + "\n" + material["password"] + "\n")
    exec_service(service, "pkill openvpn || true; nohup openvpn --config /etc/openvpn/client.conf >/tmp/openvpn.log 2>&1 &")

def wait_ip(service, address, timeout=60):
    deadline = time.time() + timeout
    while time.time() < deadline:
        result = exec_service(service, f"ip -4 addr show | grep -E 'inet {address}[ /]'", check=False)
        if result.returncode == 0:
            return True
        time.sleep(0.5)
    return False

def start_listeners(service, ports):
    for port in ports:
        exec_service(service, f"nohup sh -c 'while true; do nc -lk -p {port} >/dev/null; done' >/tmp/listener-{port}.log 2>&1 &")

def can_connect(service, host, port, source=None):
    source_arg = f"-s {source} " if source else ""
    result = exec_service(service, f"nc -z -w 2 {source_arg}{host} {port}", check=False)
    return result.returncode == 0

def wait_connect(service, host, port, source=None, timeout=20):
    deadline = time.time() + timeout
    while time.time() < deadline:
        if can_connect(service, host, port, source):
            return True
        time.sleep(0.5)
    return False

def main():
    compose("down", "-v", "--remove-orphans", check=False)
    compose("up", "-d", "--build")
    for _ in range(60):
        if exec_service("hub", "curl -fsS http://127.0.0.1:8797/healthz", check=False).returncode == 0:
            break
        time.sleep(0.5)
    else:
        raise RuntimeError("hub tidak sehat")

    version = 1
    base = snapshot(version)
    god_material_response = provision(version, {
        "account_id": 0, "kind": "god", "protocol": "wireguard",
        "address": "10.77.0.2", "generation": 1, "enabled": True,
    }, base)
    god_peer = god_material_response["peer"]
    god_material = god_material_response["material"]

    version += 1
    router_a_response = provision(version, {
        "account_id": 1, "kind": "router", "protocol": "wireguard",
        "address": "10.77.0.9", "generation": 1, "enabled": True,
    }, snapshot(version, god_peer=god_peer))
    router_a_peer = router_a_response["peer"]
    router_a_material = router_a_response["material"]

    version += 1
    owner_response = provision(version, {
        "account_id": 1, "kind": "owner", "protocol": "wireguard",
        "address": "10.77.0.10", "generation": 1, "enabled": True,
    }, snapshot(version, god_peer=god_peer, router_a_peer=router_a_peer))
    owner_peer = owner_response["peer"]
    owner_material = owner_response["material"]

    version += 1
    base = snapshot(version, god_peer=god_peer, router_a_peer=router_a_peer)
    base["peers"].append(owner_peer)
    router_b_response = provision(version, {
        "account_id": 2, "kind": "router", "protocol": "openvpn",
        "address": "10.77.0.17", "generation": 1, "enabled": True,
    }, base)
    router_b_peer = router_b_response["peer"]
    router_b_material = router_b_response["material"]

    configure_wg("god", god_material, "10.77.0.2", "10.77.0.9/32,10.77.0.17/32")
    configure_wg("router-a", router_a_material, "10.77.0.9", "10.77.0.1/32,10.77.0.2/32,10.77.0.3/32,10.77.0.10/32")
    configure_wg("owner-a", owner_material, "10.77.0.10", "10.77.0.9/32")
    configure_ovpn("router-b", router_b_material)
    check("router B OpenVPN mendapat alamat tenant", wait_ip("router-b", "10.77.0.17"))
    start_listeners("router-a", [1011, 22])
    exec_service("router-a", "nohup python3 /usr/local/bin/echo.py >/tmp/echo.log 2>&1 &")
    start_listeners("router-b", [8728, 8291, 22])
    time.sleep(1)

    check("app ke API custom router A", wait_connect("hub", "10.77.0.9", 1011, "10.77.0.3"))
    check("app tidak ke Winbox router A", not can_connect("hub", "10.77.0.9", 8291, "10.77.0.3"))
    check("app ke API router B OpenVPN", wait_connect("hub", "10.77.0.17", 8728, "10.77.0.3"))
    check("god ke Winbox router A", wait_connect("god", "10.77.0.9", 8291))
    check("god ke API router B", wait_connect("god", "10.77.0.17", 8728))
    check("god tidak ke port lain router A", not can_connect("god", "10.77.0.9", 22))
    check("owner ke Winbox router sendiri", wait_connect("owner-a", "10.77.0.9", 8291))
    check("owner tidak ke router tenant lain", not can_connect("owner-a", "10.77.0.17", 8728))
    check("router A tidak memulai ke router B", not can_connect("router-a", "10.77.0.17", 8728))
    check("router B tidak memulai ke router A", not can_connect("router-b", "10.77.0.9", 1011))
    # Ikat sumber ke alamat VPN tenant supaya paket benar benar lewat hub,
    # bukan lewat eth0 jaringan lab yang memang punya jalan internet.
    check("router A tidak ke app", not can_connect("router-a", "10.77.0.3", 8797, "10.77.0.9"))
    check("router B tidak ke internet lewat VPN", not can_connect("router-b", "1.1.1.1", 443, "10.77.0.17"))

    exec_service("router-a", "ip addr add 10.77.0.2/32 dev wg0 || true")
    check("spoofing god dari router A WireGuard ditolak", not can_connect("router-a", "10.77.0.17", 8728, "10.77.0.2"))
    exec_service("router-a", "ip addr del 10.77.0.2/32 dev wg0 || true")
    exec_service("router-b", "ip addr add 10.77.0.2/32 dev tun0 || true")
    check("spoofing god dari router B OpenVPN ditolak", not can_connect("router-b", "10.77.0.9", 1011, "10.77.0.2"))
    exec_service("router-b", "ip addr del 10.77.0.2/32 dev tun0 || true")

    # Freeze saat sesi owner aktif. Klien mengirim ping tiap detik dan
    # mencatat pong terakhir, jadi sesi lama terbukti berhenti mengalir.
    exec_service("owner-a", "nohup python3 /usr/local/bin/freeze_client.py >/tmp/freeze-session.log 2>&1 &")
    time.sleep(2)
    version += 1
    frozen = snapshot(version, active_a=False, god_peer=god_peer, router_a_peer={**router_a_peer, "enabled": False})
    frozen["peers"].extend([{**owner_peer, "enabled": False}, router_b_peer])
    agent("/v1/apply", {"snapshot": frozen})
    time.sleep(4)
    last = exec_service("owner-a", "cat /tmp/freeze-last", check=False).stdout.strip()
    session_cut = bool(last) and (time.time() - float(last) > 3)
    check("freeze memutus sesi aktif dan koneksi baru", session_cut and not can_connect("owner-a", "10.77.0.9", 8291))

    version += 1
    active = snapshot(version, god_peer=god_peer, router_a_peer=router_a_peer)
    active["peers"].extend([owner_peer, router_b_peer])
    agent("/v1/apply", {"snapshot": active})
    check("unfreeze mengembalikan app", wait_connect("hub", "10.77.0.9", 1011, "10.77.0.3", timeout=60))
    check("unfreeze mengembalikan owner", wait_connect("owner-a", "10.77.0.9", 8291, timeout=60))

    # Rotasi router A.
    old_material = router_a_material
    version += 1
    rotated_response = provision(version, {
        "account_id": 1, "kind": "router", "protocol": "wireguard",
        "address": "10.77.0.9", "generation": 2, "enabled": True,
    }, active)
    router_a_peer = rotated_response["peer"]
    router_a_material = rotated_response["material"]
    configure_wg("router-a", router_a_material, "10.77.0.9", "10.77.0.1/32,10.77.0.2/32,10.77.0.3/32,10.77.0.10/32")
    start_listeners("router-a", [1011, 8291])
    check("rotasi router A kunci baru bekerja", wait_connect("hub", "10.77.0.9", 1011, "10.77.0.3"))
    configure_wg("old-router-a", old_material, "10.77.0.9", "10.77.0.1/32,10.77.0.3/32")
    check("kunci lama router A ditolak sesudah rotasi", not can_connect("old-router-a", "10.77.0.3", 8797))

    # Revoke owner, rollback agent, lalu revoke lagi.
    version += 1
    revoked = snapshot(version, god_peer=god_peer, router_a_peer=router_a_peer)
    revoked["peers"].extend([{**owner_peer, "enabled": False}, router_b_peer])
    agent("/v1/apply", {"snapshot": revoked})
    check("revoke owner memutus akses", not can_connect("owner-a", "10.77.0.9", 8291))
    agent("/v1/rollback", {})
    check("rollback agent mengembalikan policy sebelumnya", wait_connect("owner-a", "10.77.0.9", 8291))
    version += 1
    revoked["version"] = version
    agent("/v1/apply", {"snapshot": revoked})
    check("revoke owner sesudah rollback kembali terpasang", not can_connect("owner-a", "10.77.0.9", 8291))

    # Reboot hub, state dan policy harus kembali.
    compose("restart", "hub")
    for _ in range(60):
        if exec_service("hub", "curl -fsS http://127.0.0.1:8797/healthz", check=False).returncode == 0:
            break
        time.sleep(0.5)
    check("sesudah reboot hub app ke router A", wait_connect("hub", "10.77.0.9", 1011, "10.77.0.3", timeout=30))
    check("sesudah reboot hub app ke router B OpenVPN", wait_connect("hub", "10.77.0.17", 8728, "10.77.0.3", timeout=30))
    check("sesudah reboot hub owner tetap dicabut", not can_connect("owner-a", "10.77.0.9", 8291))

    print(f"\nHasil lab VPN: {len(passed)} lulus, {len(failed)} gagal")
    if failed:
        print("Gagal:", ", ".join(failed))
        return 1
    return 0

if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except Exception as exc:
        print("LAB GAGAL:", exc, file=sys.stderr)
        compose("ps", check=False)
        compose("logs", "--tail=100", "hub", check=False)
        raise
