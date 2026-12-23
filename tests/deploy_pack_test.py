#!/usr/bin/env python3
"""Test statis deploy pack produksi Mikhmon.

Jalankan: python3 tests/deploy_pack_test.py
Test ini tidak butuh PHP, Docker, host, atau jaringan.
"""
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parent.parent
failures = []


def check(name, condition):
    print(("LULUS " if condition else "GAGAL ") + name)
    if not condition:
        failures.append(name)


def read(path):
    return (ROOT / path).read_text(encoding="utf-8")


check("VERSION tetap 0.13.0", read("VERSION").strip() == "0.13.0")

env = read(".env.example")
for needle in [
    "MIKHMON_BASE_URL=https://mikhmon.vandiza.com",
    "MIKHMON_IMAGE_TAG=0.13.0",
    "MIKHMON_PAYMENT_PROVIDER=manual",
    "MIKHMON_MAIL_FROM=support@vandiza.com",
    "MIKHMON_VPN_ENDPOINT=vpn.mikhmon.vandiza.com",
    "MIKHMON_VPN_WIREGUARD_PORT=51820",
]:
    check("env contoh memuat " + needle, needle in env)
check("env contoh tanpa domain contoh lama", "contoh.id" not in env and "0.12.0" not in env)

for compose in ["docker-compose.yml", "docker-compose.vpn.yml"]:
    text = read(compose)
    check(compose + " memakai tag bawaan 0.13.0", "0.13.0" in text and "0.11.1" not in text)
check(
    "compose endpoint VPN produksi",
    read("docker-compose.yml").count("vpn.mikhmon.vandiza.com") >= 2
    and "mikhmon.invalid" not in read("docker-compose.yml"),
)

caddy = read("deploy/Caddyfile.example")
check("Caddyfile HTTPS mikhmon", "mikhmon.vandiza.com {" in caddy)
check("Caddyfile proxy ke aplikasi lokal", "reverse_proxy 127.0.0.1:8323" in caddy)
check("Caddyfile tidak melayani endpoint VPN sebagai HTTP", "\nvpn.mikhmon.vandiza.com {" not in caddy)
check("PHP image menerima bukti bayar sampai 5 MB", "upload_max_filesize=5M" in read("Dockerfile") and "post_max_size=6M" in read("Dockerfile"))

runbook = read("docs/production-runbook.md")
for needle in [
    "Type A, Name mikhmon",
    "Type A, Name vpn.mikhmon",
    "DNS only",
    "UDP 51820",
    "TCP 1195",
    "Urutan deploy host kosong",
    "Checklist SMTP",
    "SPF",
    "DKIM",
    "DMARC",
    "Backup keluar server",
    "Restore drill",
    "Monitoring dan alert",
    "08.00 sampai 21.00 WIB",
    "Jangan pasang Mikhmon pada host Velonix produksi",
]:
    check("runbook memuat " + needle, needle in runbook)

public = read("src/public_pages.php")
for route in ["/panduan", "/syarat-layanan", "/privasi", "/refund", "/kontak"]:
    check("halaman publik " + route, ("'" + route + "'") in public)
for needle in [
    "Rp10.000",
    "Rp15.000",
    "7 hari",
    "satu router",
    "20 menit",
    "08.00 sampai 21.00 WIB",
    "support@vandiza.com",
]:
    check("copy publik memuat " + needle, needle in public)
check("copy publik tanpa klaim RouterOS 6", "RouterOS 6" not in public)
check("copy publik tanpa nama merchant pembayaran", "ShopeePay" not in public)

# Teks terlihat pada halaman publik tidak memakai dash marks.
bodies = re.findall(r"<<<'HTML'\n(.*?)\nHTML\]", public, flags=re.S)
check("badan halaman publik terbaca test", len(bodies) == 5)
visible = re.sub(r"<[^>]+>", " ", "\n".join(bodies))
check("copy publik tanpa dash marks", not any(mark in visible for mark in ["-", "–", "—"]))

index = read("public/index.php")
check("index memuat halaman publik", "public_page($path)" in index)
check("footer publik memuat jam layanan", "08.00 sampai 21.00 WIB" in index)
landing = index[index.index("if ($path === '/'"):index.index("if ($path === '/daftar')")]
check("landing tanpa klaim RouterOS 6", "RouterOS 6" not in landing)
check("landing tanpa nama merchant pembayaran", "ShopeePay" not in landing)

deploy = read("scripts/deploy.sh")
check("deploy menolak secret contoh", "secret contoh di .env belum diganti" in deploy)
check("deploy membaca flag VPN dari env", "MIKHMON_VPN_ENABLED" in deploy and "env_value" in deploy)

if failures:
    print("\nHasil: %d gagal" % len(failures))
    sys.exit(1)
print("\nHasil: semua test deploy pack lulus")
