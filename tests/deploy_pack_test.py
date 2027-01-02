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


check("VERSION tetap 0.14.8", read("VERSION").strip() == "0.14.8")

env = read(".env.example")
for needle in [
    "MIKHMON_BASE_URL=https://mikhmon.vandiza.com",
    "MIKHMON_IMAGE_TAG=0.14.8",
    "MIKHMON_PAYMENT_PROVIDER=manual",
    "MIKHMON_QRIS_STATIC_IMAGE=/var/www/html/storage/payment_qr/qris-statis.png",
    "MIKHMON_QRIS_MERCHANT_NAME=Vandiza Tech",
    "MIKHMON_QRIS_CODE_QUARANTINE_DAYS=14",
    "MIKHMON_MAIL_FROM=mikhmon@vandiza.com",
    "MIKHMON_VPN_ENDPOINT=vpn.mikhmon.vandiza.com",
    "MIKHMON_VPN_WIREGUARD_PORT=51820",
]:
    check("env contoh memuat " + needle, needle in env)
check("env contoh tanpa domain contoh lama", "contoh.id" not in env and "0.12.0" not in env)
check("env contoh QR statis di luar folder publik", "storage/payment_qr/qris-statis.png" in env
      and "public" not in env.split("MIKHMON_QRIS_STATIC_IMAGE=")[1].splitlines()[0])
compose = read("docker-compose.yml")
for needle in ["MIKHMON_QRIS_STATIC_IMAGE", "MIKHMON_QRIS_MERCHANT_NAME",
               "MIKHMON_QRIS_CODE_QUARANTINE_DAYS"]:
    check("compose meneruskan " + needle, needle in compose)

for compose in ["docker-compose.yml", "docker-compose.vpn.yml"]:
    text = read(compose)
    check(compose + " memakai tag bawaan 0.14.8", "0.14.8" in text and "0.11.1" not in text)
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
    "Urutan deploy di Vandiza-server-02",
    "Checklist SMTP",
    "SPF",
    "DKIM",
    "DMARC",
    "Backup keluar server",
    "Restore drill",
    "Monitoring dan alert",
    "08.00 sampai 21.00 WIB",
    "Jangan pasang Mikhmon pada Vandiza-server-01 produksi Velonix",
    "QRIS statis",
    "kode unik Rp1 sampai Rp999",
    "karantina 14 hari",
    "ID transaksi merchant",
    "pemeriksaan manual",
    "nama pembayar",
]:
    check("runbook memuat " + needle, needle in runbook)

public = read("src/public_pages.php")
for route in ["/panduan", "/syarat-layanan", "/privasi", "/refund", "/kontak"]:
    check("halaman publik " + route, ("'" + route + "'") in public)
for needle in [
    "Rp10.000",
    "Rp15.000",
    "full 1 bulan (30 hari)",
    "satu router",
    "kode unik Rp1 sampai Rp999",
    "Jangan dibulatkan, tiga digit terakhir adalah penanda order Anda",
    "nama pembayar",
    "24 jam",
    "pemeriksaan manual",
    "08.00 sampai 21.00 WIB",
    "support@vandiza.com",
    "Versi legal 2026.12.27.3",
    "mikhmon@vandiza.com",
    "nama penerima yang tampil pada order Anda",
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
check("landing copy kode unik jangan dibulatkan",
      "jangan dibulatkan karena tiga digit terakhir adalah penanda order" in landing
      and "20 menit" not in landing)
payments = read("src/payments.php")
for needle in ["qris_static_config", "qris_used_unique_codes", "payment_proof_hashes",
               "merchant_txn_id", "manual_review", "payer_names_match",
               "BEGIN IMMEDIATE"]:
    check("payments memuat " + needle, needle in payments)
check("payments tanpa terbit QR dinamis per order", "issue_manual_qris" not in payments
      and "qr_expires_at" not in payments)
index_all = index
check("admin tanpa unggah QR per order dan tanpa lunas tanpa verifikasi",
      "'payment_qr'" not in index_all and "'payment_paid'" not in index_all
      and "merchant_txn_id" in index_all and "payer_name" in index_all)

# Gerbang verifikasi email dan keamanan reset serta sesi.
auth = read("src/auth.php")
for needle in [
    "email_verification_ttl_seconds",
    "password_reset_ttl_seconds",
    "hash('sha256', $token)",
    "'/verifikasi-email#token='",
    "'/reset-kata-sandi#token='",
    "session_version=session_version+1",
    "request_email_verification_resend",
    "notify_duplicate_registration",
    "scrub_pending_sensitive_email",
]:
    check("auth memuat " + needle, needle in auth)
bootstrap = read("src/bootstrap.php")
for needle in [
    "email_verifications",
    "session_version",
    "sensitive_expires_at",
    "purge_sensitive_email_outbox",
    "production_base_url",
    "MIKHMON_BASE_URL production wajib persis",
]:
    check("bootstrap memuat " + needle, needle in bootstrap)
check("tautan token tidak memakai query string",
      "?token=" not in auth and "?token=" not in index
      and "?token=" not in read("src/admin_customers.php"))
check("compose base URL production terkunci",
      read("docker-compose.yml").count(
          "MIKHMON_BASE_URL: ${MIKHMON_BASE_URL:-https://mikhmon.vandiza.com}") == 2)
check("Caddy menghapus token dari access log", "delete token" in caddy)
dockerfile = read("Dockerfile")
check("Apache access log tanpa query string",
      "%U" in dockerfile and "CustomLog /dev/stdout" in dockerfile)
check("app.js memindahkan token fragment ke formulir",
      "#token=" in read("public/assets/app.js")
      and "replaceState" in read("public/assets/app.js"))
check("copy publik trial mulai sesudah verifikasi email",
      "sejak email Anda terverifikasi" in public
      and "hari email terverifikasi" in public)
check("index gerbang belum terverifikasi",
      "/verifikasi-email" in index and "account_email_verified" in index)
check("pembayaran menolak belum terverifikasi",
      "Verifikasi email Anda dulu sebelum membuat order" in payments)
check("VPN menolak belum terverifikasi",
      "Verifikasi email Anda dulu sebelum membuat VPN" in read("src/vpn.php"))

deploy = read("scripts/deploy.sh")
check("deploy menolak secret contoh", "secret contoh di .env belum diganti" in deploy)
check("deploy membaca flag VPN dari env", "MIKHMON_VPN_ENABLED" in deploy and "env_value" in deploy)
check("deploy menolak base URL production yang salah",
      "MIKHMON_BASE_URL production wajib persis https://mikhmon.vandiza.com" in deploy)

# Gerbang trusted proxy, rate limit endpoint mahal, pengerasan admin.
check("env contoh proxy tepercaya eksplisit",
      "MIKHMON_TRUSTED_PROXIES=172.30.77.1/32,127.0.0.1/32,::1/128" in env
      and "MIKHMON_TRUST_PROXY=" not in env)
check("env contoh faktor kedua admin TOTP mode normal",
      "MIKHMON_ADMIN_ACCESS_MODE=totp" in env
      and "Mode off hanya darurat" in env)
compose_text = read("docker-compose.yml")
check("compose subnet Docker dipin untuk gateway Caddy",
      "subnet: 172.30.77.0/24" in compose_text
      and "gateway: 172.30.77.1" in compose_text
      and "MIKHMON_TRUSTED_PROXIES" in compose_text
      and "MIKHMON_TRUST_PROXY" not in compose_text)
vpn_compose = read("docker-compose.vpn.yml")
check("compose VPN agent pada jaringan dipin yang sama",
      "mikhmon_net" in vpn_compose and "networks: !override []" in vpn_compose)
prod_vpn = read("docker-compose.production-vpn.yml")
# Agent dan worker sama sama berbagi namespace app. Worker terpisah
# tidak punya route ke router VPN dan retry sinkronisasi antrean
# akan selalu gagal, jadi alamat tetap worker lama tidak boleh
# kembali dan agent hanya mendengar loopback.
check("compose VPN production agent dan worker berbagi namespace app",
      prod_vpn.count("network_mode: service:mikhmon") == 2
      and "networks: !override []" in prod_vpn
      and '"51820:51820/udp"' in prod_vpn
      and '"1195:1195/tcp"' in prod_vpn
      and "VPN_AGENT_LISTEN: 127.0.0.1:8797" in prod_vpn
      and "VPN_AGENT_ALLOW_CIDR: 127.0.0.1/32" in prod_vpn
      and "VPN_APP_ALLOW_CIDR: 172.30.77.1/32" in prod_vpn
      and prod_vpn.count("MIKHMON_VPN_AGENT_URL: http://127.0.0.1:8797") == 2
      and "172.30.77.11" not in prod_vpn
      and "172.30.77.10:8797" not in prod_vpn
      and "image: mikhmon-vpn-agent:${MIKHMON_IMAGE_TAG:-0.14.8}" in prod_vpn
      and "MIKHMON_VPN_IMAGE_TAG" not in prod_vpn)
agent_dockerfile = read("agent/Dockerfile")
check("base image agent dipin tag eksplisit dan digest",
      "FROM golang:1.23.12-bookworm@sha256:" in agent_dockerfile
      and "FROM debian:13-slim@sha256:" in agent_dockerfile
      and "golang:1.23-bookworm " not in agent_dockerfile
      and "debian:trixie-slim" not in agent_dockerfile)
check("Caddy menulis ulang header forwarded dari koneksi langsung",
      "header_up X-Forwarded-For {remote_host}" in caddy
      and "header_up X-Forwarded-Proto {scheme}" in caddy)
for needle in ["trusted_proxy_cidrs", "function client_ip", "function request_is_https",
               "rate_limit_events", "function rate_limit_allow",
               "function expensive_rate_allow", "function generate_voucher_rate_allow",
               "function ensure_admin_from_env", "admin_env_dinonaktifkan",
               "MIKHMON_TRUSTED_PROXIES tidak boleh mempercayai semua alamat"]:
    check("bootstrap memuat " + needle, needle in bootstrap)
check("header forwarded hanya dibaca dari proxy tepercaya",
      "ip_is_trusted_proxy($remote)" in bootstrap
      and "MIKHMON_TRUST_PROXY') === '1'" not in bootstrap
      and "MIKHMON_TRUST_PROXY') === '1'" not in index)
check("index memakai IP klien bukan REMOTE_ADDR mentah",
      "REMOTE_ADDR" not in index and "client_ip()" in index
      and "REMOTE_ADDR" not in read("src/operator.php"))
for needle in ["admin_step_up_confirm", "admin_step_up_fresh",
               "admin_password_fresh_confirm", "admin_second_factor_ready",
               "MIKHMON_ADMIN_ACCESS_MODE", "admin_totp_begin_pending",
               "admin_totp_confirm_pending", "admin_totp_login_verify",
               "admin_totp_regenerate_recovery", "admin_totp_reset_account",
               "admin_totp_aktivasi", "admin_totp_login_berhasil",
               "admin_totp_login_gagal", "admin_totp_recovery_dipakai",
               "admin_totp_recovery_regenerasi", "admin_totp_reset_darurat",
               "hash_hmac('sha256', admin_recovery_code_normalize($code), app_key())",
               "random_bytes(20)", "last_counter<?"]:
    check("auth memuat " + needle, needle in auth)
for needle in ["admin_totp", "admin_recovery_codes", "delete_admin_totp_rows"]:
    check("bootstrap memuat " + needle, needle in bootstrap)
for needle in ["admin_step_up", "god_confirm", "admin_password",
               "Faktor kedua admin belum aktif, mode off darurat",
               "/admin/aktivasi-totp", "/admin/verifikasi-totp",
               "/admin/recovery-codes", "admin_totp_regen_recovery",
               "qr_svg($pendingSecret['otpauth_uri']", "admin_no_store_headers",
               "require_admin_full", "vpn_god_fingerprint",
               "expensive_rate_allow('buat-order'",
               "expensive_rate_allow('unggah-bukti-bayar'",
               "expensive_rate_allow('vpn-buat-rotasi'",
               "expensive_rate_allow('vpn-reveal'",
               "expensive_rate_allow('unduh-berkas-pembayaran'",
               "expensive_rate_allow('unduh-tema-login'"]:
    check("index memuat " + needle, needle in index)
operator = read("src/operator.php")
for needle in ["expensive_rate_allow('refresh-router'",
               "generate_voucher_rate_allow",
               "expensive_rate_allow('sinkron-voucher'",
               "expensive_rate_allow('cetak-batch'",
               "expensive_rate_allow('export-laporan'",
               "expensive_rate_allow('backup-router'",
               "expensive_rate_allow('uji-router'"]:
    check("operator memuat " + needle, needle in operator)
vpn = read("src/vpn.php")
check("rotasi god mencatat sidik lama dan baru",
      "vpn_public_key_fingerprint" in vpn and "sidik lama" in vpn
      and "sidik baru" in vpn and "vpn_god_rotate_pending" in vpn)
admin_customers = read("src/admin_customers.php")
check("suspend mencabut sesi dan token",
      "session_version = session_version + 1" in admin_customers
      and "UPDATE password_resets SET used_at" in admin_customers)
check("deploy menolak production tanpa proxy tepercaya eksplisit",
      "MIKHMON_TRUSTED_PROXIES production wajib diisi eksplisit" in deploy)
check("deploy menerima totp dan off darurat, menolak mode lain",
      "ADMIN_ACCESS_MODE" in deploy
      and "hanya boleh totp untuk mode normal atau off untuk darurat" in deploy
      and "mode darurat tanpa TOTP admin" in deploy)
check("compose bawaan mode TOTP admin",
      compose_text.count("MIKHMON_ADMIN_ACCESS_MODE: ${MIKHMON_ADMIN_ACCESS_MODE:-totp}") == 2)
reset_script = read("scripts/admin_totp_reset.php")
check("reset TOTP darurat hanya CLI dengan konfirmasi eksplisit",
      "php_sapi_name() !== 'cli'" in reset_script
      and "--konfirmasi=RESET-TOTP-ADMIN" in reset_script
      and "admin_totp_reset_account" in reset_script
      and "akses shell server Bagus atau operator berwenang" in reset_script)
check("panel tanpa tombol mematikan TOTP",
      "admin_totp_disable" not in index and "totp_off" not in index
      and "TOTP tidak bisa dimatikan dari panel" in index)
check("worker membersihkan catatan rate limit",
      "DELETE FROM rate_limit_events" in read("scripts/worker.php"))
for needle in ["MIKHMON_TRUSTED_PROXIES", "172.30.77.1",
               "Konfirmasi kata sandi admin", "sidik kunci god",
               "Rotasi admin lewat environment", "Faktor kedua admin",
               "MIKHMON_ADMIN_ACCESS_MODE=totp", "recovery codes",
               "scripts/admin_totp_reset.php", "RESET-TOTP-ADMIN",
               "aktivasi TOTP baru", "TOTP"]:
    check("runbook memuat " + needle, needle in runbook)

# Gerbang legal dan dokumen operasi.
readme = read("README.md")
onboarding = read("docs/onboarding-trial.md")
backup_doc = read("docs/backup-restore-rollback-monitoring.md")
vpn_doc = read("docs/vpn-runbook.md")
checklist = read("docs/checklist-review.md")
for name, text in [
    ("README", readme), ("runbook", runbook),
    ("backup", backup_doc), ("vpn", vpn_doc), ("checklist", checklist),
]:
    check(name + " menyebut Vandiza-server-02", "Vandiza-server-02" in text or "server-02" in text)
for needle in [
    "satu akun satu router",
    "Standar hanya VPN router",
    "satu akses owner",
    "Salah nominal, bayar dua kali",
    "jangan menambah kekurangan",
    "Retensi yang benar sekarang",
    "metadata",
    "audit log belum dibersihkan otomatis",
    "backup lokal bergulir",
    "Permintaan hapus akun dan data",
    "Belum ada tombol hapus akun mandiri",
    "daftar akun terhapus",
    "Keputusan legal terkunci",
    "versi legal 2026.12.27.1",
    "docs/legal-terkunci-2026-12-27.md",
    "tidak membuka publik",
    "tidak menjanjikan bantuan 24 jam atau tim",
]:
    check("runbook legal memuat " + needle, needle in " ".join(runbook.split()))
check("runbook tanpa rencana VPS baru atau host kosong",
      "VPS belum dibeli" not in runbook and "beli VPS khusus" not in runbook
      and "Urutan deploy host kosong" not in runbook)
check("README tanpa VPS khusus belum dibeli",
      "VPS khusus belum dibeli" not in readme and "host khusus terpisah" not in readme)
for needle in [
    "Batas router dan VPN Remote",
    "Berhenti dan menghapus akun",
    "Catatan pengiriman tanpa isi token",
    "penanda berkas bukti",
    "Bila Anda membayar dua kali",
    "penghapusan akun dan data",
    "jangan menambah kekurangan",
]:
    check("copy publik legal memuat " + needle, needle in public)
check("copy publik tanpa janji bantuan 24 jam atau tim besar",
      "24/7" not in public and "tim besar" not in public
      and "sepanjang hari" not in public)
check("onboarding salah nominal dan hapus akun",
      "Salah nominal, bayar dua kali" in onboarding
      and "Permintaan" in onboarding and "hapus akun" in onboarding)
check("checklist gerbang legal lengkap",
      "## Legal dan dokumen operasi" in checklist
      and "Isolasi Vandiza-server-02" in checklist
      and "Keputusan legal Bagus" in checklist)
check("env contoh server-02 terisolasi",
      "Vandiza-server-02" in env and "host khusus Mikhmon" not in env)


# Gerbang login Google.
google_auth = read("src/google_auth.php")
google_doc = read("docs/login-google.md")
check("env contoh Google kosong aman dan redirect persis",
      "MIKHMON_GOOGLE_CLIENT_ID=\n" in env
      and "MIKHMON_GOOGLE_CLIENT_SECRET=\n" in env
      and "https://mikhmon.vandiza.com/auth/google/callback" in env)
check("compose Google hanya ke aplikasi bukan worker",
      compose_text.count("MIKHMON_GOOGLE_CLIENT_ID: ${MIKHMON_GOOGLE_CLIENT_ID:-}") == 1
      and compose_text.count("MIKHMON_GOOGLE_CLIENT_SECRET: ${MIKHMON_GOOGLE_CLIENT_SECRET:-}") == 1)
for needle in [
    "google_oauth_begin_session", "google_oauth_consume_session",
    "code_challenge_method", "S256", "openid email profile",
    "https://accounts.google.com/o/oauth2/v2/auth",
    "https://oauth2.googleapis.com/token",
    "https://www.googleapis.com/oauth2/v3/certs",
    "google_verify_id_token", "google_email_authoritative",
    "google_resolve_identity", "oauth_identities",
    "https://mikhmon.vandiza.com/auth/google/callback",
]:
    check("google auth memuat " + needle, needle in google_auth)
check("bootstrap skema identitas OAuth dan hapus rotasi admin",
      "CREATE TABLE IF NOT EXISTS oauth_identities" in bootstrap
      and "UNIQUE(provider, subject)" in bootstrap
      and "UNIQUE(provider, account_id)" in bootstrap
      and bootstrap.count("delete_oauth_identity_rows($pdo") >= 4)
check("reset kata sandi menghapus tautan Google",
      "delete_oauth_identity_rows($db" in auth
      and "tautan_google_dihapus" in auth)
for needle in [
    "/auth/google/mulai", "/auth/google/tautkan", "/auth/google/callback",
    "google_button_form('Masuk dengan Google')",
    "google_button_form('Daftar dengan Google')",
    "google_link_section($acc, true)",
    "admin_pending_session_start($acc, 'verify'",
    "form-action 'self' https://accounts.google.com",
]:
    check("index Google memuat " + needle, needle in index)
check("Caddy menghapus code dan state Google dari access log",
      "delete code" in caddy and "delete state" in caddy)
check("deploy menolak konfigurasi Google sebagian",
      "wajib sama sama kosong untuk nonaktif aman" in deploy
      and "apps.googleusercontent.com" in deploy
      and "login Google belum aktif" in deploy)
for needle in [
    "Create client", "Web application", "Mikhmon Vandiza",
    "https://mikhmon.vandiza.com/auth/google/callback",
    "support@vandiza.com", "vandiza.com", "External",
    "openid", "email", "profile", "Secure Vault",
    "Jangan kirim client secret lewat chat",
    "versi legal 2026.12.27.3",
]:
    check("dokumen login Google memuat " + needle, needle in google_doc)
check("copy publik Google email sama dan data identitas",
      "emailnya sama persis" in public
      and "penanda identitas Google" in public
      and "tidak menyimpan token akses Google" in public)
check("runbook dan checklist gerbang login Google",
      "## Login Google" in runbook
      and "docs/login-google.md" in runbook
      and "Login Google aman" in checklist)

# Gerbang anti pre-hijacking, race pembayaran, dan profil deploy.
check("auth mencabut kredensial pra-verifikasi",
      "revokePreverificationCredentials" in auth
      and "kredensial_praverifikasi_dicabut" in auth
      and "credentials_revoked" in google_auth
      and "revoke_unverified_tenant_credentials" in bootstrap
      and "2027.01.01.1" in bootstrap)
check("formulir verifikasi meminta kata sandi baru pemilik",
      'id="verifikasi-password"' in index
      and "consume_email_verification((string)($_POST['token'] ?? '')," in index)
check("transisi pembayaran atomik bersyarat status terbuka",
      payments.count("status IN ('pending','awaiting_verification','manual_review')") >= 5
      and payments.count("rowCount() !== 1") >= 4
      and "expected_proof_hash" in payments
      and "expected_payer_name" in payments
      and "proof_changed" in payments)
profile = read("scripts/compose_profile.sh")
check("profil deploy production menolak staging dan wajib override",
      "production-vpn" in profile
      and "MIKHMON_PRODUCTION_COMPOSE_OVERRIDE" in profile
      and "Profil kosong atau staging-vpn ditolak" in profile
      and "-f docker-compose.yml -f $MIKHMON_PRODUCTION_COMPOSE_OVERRIDE_RESOLVED -f docker-compose.production-vpn.yml" in profile
      and "mikhmon_check_production_topology" in profile)
for script in ["scripts/deploy.sh", "scripts/rollback.sh",
               "scripts/backup_host.sh", "scripts/smoke.sh",
               "scripts/monitor_check.sh"]:
    text = read(script)
    check(script + " memakai profil compose satu pintu",
          "compose_profile.sh" in text
          and "docker-compose.vpn.yml" not in text)
check("env contoh profil production eksplisit",
      "MIKHMON_DEPLOY_PROFILE=production-vpn" in env
      and "MIKHMON_PRODUCTION_COMPOSE_OVERRIDE=/opt/mikhmon-vandiza/docker-compose.production-server.yml" in env)
check("runbook deploy production tanpa compose staging manual",
      "MIKHMON_DEPLOY_PROFILE wajib production-vpn" in runbook
      and "docker compose -f docker-compose.yml -f docker-compose.vpn.yml" not in runbook
      and "## Deploy production" in vpn_doc)

# Gerbang audit ulang agent dan ops: rollback agent, bukti commit,
# topologi per service, OpenVPN, backup bundle, alert, Winbox.
deploy2 = read("scripts/deploy.sh")
for needle in [
    "MIKHMON_GIT_COMMIT=<hex 7-40>",
    ".git-commit",
    "production wajib bukti commit eksplisit",
    'docker tag "$PREV_AGENT_ID" "mikhmon-vpn-agent:$PREV_AGENT_TAG"',
    "AGENT_IMAGE_TAG=",
    "AGENT_IMAGE_ID=",
    "manifest.env",
    "Image rollback agent terbukti",
    "Rollback otomatis tidak lengkap",
]:
    check("deploy audit memuat " + needle, needle in deploy2)
rollback2 = read("scripts/rollback.sh")
for needle in [
    "image agent mikhmon-vpn-agent:$TARGET_TAG tidak ada",
    'docker tag "$CURRENT_AGENT_ID" "mikhmon-vpn-agent:$CURRENT_TAG"',
    "AGENT_IMAGE_ID=",
    "manifest.env",
]:
    check("rollback audit memuat " + needle, needle in rollback2)
profile2 = read("scripts/compose_profile.sh")
for needle in [
    "mikhmon_service_block",
    "worker production-vpn wajib network_mode service:mikhmon",
    "vpn-agent production-vpn wajib network_mode service:mikhmon",
    "image worker wajib mikhmon-vandiza:$deploy_tag",
    "image vpn-agent wajib mikhmon-vpn-agent:$deploy_tag",
    "VPN_AGENT_LISTEN: 127.0.0.1:8797",
    "VPN_AGENT_ALLOW_CIDR: 127.0.0.1/32",
    "MIKHMON_VPN_AGENT_URL: http://127.0.0.1:8797",
]:
    check("topologi audit memuat " + needle, needle in profile2)
agent_apply = read("agent/apply.go")
check("OpenVPN status-version 2 tanpa baris route",
      "status-version 2" in agent_apply
      and "\nroute 10.77.0.0" not in agent_apply)
for needle in ["scheduleOpenVPNRetry", "openVPNRetryLoop",
               "scheduleWireGuardRetry", "wireGuardRetryLoop",
               "monitorWireGuardGo", "wireGuardStatus"]:
    check("agent supervisi memuat " + needle, needle in agent_apply)
check("health agent memuat wireguard",
      '"wireguard": wireGuard' in read("agent/main.go"))
vpn2 = read("src/vpn.php")
check("script RouterOS mendeteksi port Winbox tenant tanpa local lintas baris",
      ":local winboxPort" not in vpn2
      and vpn2.count('set [find name="winbox"] disabled=no') == 1
      and 'set [find name="winbox"] port=' not in vpn2
      and vpn2.count('dst-port=[/ip service get [/ip service find name="winbox"] port]') >= 2
      and vpn2.count('set [find name="api"] port=$apiPort disabled=no') == 1
      and "verify-server-certificate=yes" in vpn2
      and "function vpn_router_script_tail" in vpn2)


# Regresi VPN dicabut lalu dibuat ulang dan zona bahaya hapus router.
vpn3 = read("src/vpn.php")
check("generation VPN dihitung dari semua status termasuk revoked",
      vpn3.count("COALESCE(MAX(generation),0)+1") >= 2
      and "function vpn_reserve_peer" in vpn3
      and "idx_vpn_peers_one_pending" in vpn3
      and "status IN ('active','frozen')" in vpn3)
check("mutasi VPN diserialisasi antar proses",
      "function vpn_with_mutation_lock" in vpn3
      and "vpn-mutation.lock" in vpn3
      and "vpn_provision_locked" in vpn3
      and "vpn_revoke_locked" in vpn3
      and "vpn_reconcile_all_locked" in vpn3)
index_php = read("public/index.php")
check("flash VPN memakai pesan ramah bukan SQL mentah",
      index_php.count("vpn_friendly_error_message($ex)") >= 3
      and "flash('VPN belum aktif: ' . $ex->getMessage()" not in index_php
      and "flash('God VPN belum aktif: ' . $ex->getMessage()" not in index_php)
operator = read("src/operator.php")
check("hapus router terlihat sebagai zona bahaya dengan akibat jelas",
      "danger-zone" in operator
      and "Hapus router " in operator
      and "data-confirm" in operator
      and "Profil, voucher, user hotspot, dan antrean sync tetap ada" in operator
      and "Data pada router fisik tidak dihapus" in operator
      and "Cabut VPN router dan owner sekalian" in operator
      and "setting_set($db, 'operator_snapshot_' . $id, '')" in operator
      and 'name="confirm_name"' in operator
      and "hash_equals((string)$router['name']" in operator
      and "expensive_rate_allow('vpn-cabut'" in operator
      and operator.index("$dangerForms\n        . '<section class=\"card\"><h2>Tambah router</h2>'") > 0)
check("konfirmasi hapus dan zona bahaya ramah ponsel",
      "getAttribute('data-confirm')" in read("public/assets/app.js")
      and ".danger-zone" in read("public/assets/app.css")
      and ".danger-zone .btn{width:100%" in read("public/assets/app.css"))

if failures:
    print("\nHasil: %d gagal" % len(failures))
    sys.exit(1)
print("\nHasil: semua test deploy pack lulus")
