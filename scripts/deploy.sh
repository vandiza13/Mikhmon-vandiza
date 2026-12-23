#!/usr/bin/env sh
# Deploy Mikhmon pada host khusus Mikhmon.
# Pakai: ./scripts/deploy.sh
# Nilai MIKHMON_VPN_ENABLED dan MIKHMON_PORT dibaca dari .env bila belum
# diatur di shell. Skrip ini tidak membeli host, tidak mengubah DNS, dan
# tidak menyentuh layanan lain.
set -eu
cd "$(dirname "$0")/.."
test -f .env

env_value() {
  # Ambil nilai sederhana KEY=value dari .env tanpa menjalankan isinya.
  grep -E "^$1=" .env | tail -n 1 | cut -d= -f2- || true
}

if [ -z "${MIKHMON_VPN_ENABLED:-}" ]; then
  MIKHMON_VPN_ENABLED="$(env_value MIKHMON_VPN_ENABLED)"
fi
if [ -z "${MIKHMON_PORT:-}" ]; then
  MIKHMON_PORT="$(env_value MIKHMON_PORT)"
fi
MIKHMON_PORT="${MIKHMON_PORT:-8323}"

if grep -Eq '^(MIKHMON_ADMIN_PASSWORD|MIKHMON_APP_KEY|MIKHMON_VPN_AGENT_TOKEN)=ganti-' .env; then
  echo "Deploy ditolak: secret contoh di .env belum diganti." >&2
  exit 1
fi
if [ "$(env_value MIKHMON_ENV)" = "production" ] && [ -z "$(env_value MIKHMON_SMTP_HOST)" ]; then
  echo "Peringatan: SMTP masih kosong. Email reset dan notifikasi belum bisa terkirim." >&2
fi

COMPOSE="docker compose"
if [ "${MIKHMON_VPN_ENABLED:-0}" = "1" ]; then
  COMPOSE="docker compose -f docker-compose.yml -f docker-compose.vpn.yml"
fi

$COMPOSE config --quiet
# Backup sebelum deploy hanya bila container aplikasi memang sudah berjalan.
# Pada host kosong perintah ini gagal dengan aman dan deploy tetap lanjut.
$COMPOSE exec -T mikhmon php scripts/backup.php /var/www/html/storage/backup-before-deploy || true

if [ "${MIKHMON_VPN_ENABLED:-0}" = "1" ]; then
  $COMPOSE build mikhmon worker vpn-agent
  $COMPOSE up -d vpn-agent mikhmon worker
else
  $COMPOSE build mikhmon worker
  $COMPOSE up -d mikhmon worker
fi

for i in $(seq 1 30); do
  if curl -fsS "http://127.0.0.1:${MIKHMON_PORT}/readyz" >/dev/null; then
    echo "Deploy sehat di http://127.0.0.1:${MIKHMON_PORT}/readyz"
    $COMPOSE ps
    exit 0
  fi
  sleep 2
done

echo "Deploy belum sehat, periksa log berikut." >&2
$COMPOSE ps >&2 || true
$COMPOSE logs --tail=80 mikhmon worker >&2 || true
exit 1
