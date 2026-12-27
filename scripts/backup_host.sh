#!/usr/bin/env sh
# Backup harian dari host: jalankan backup di container, verifikasi folder
# hasilnya, lalu salin keluar volume ke backups/ di host agar wrapper
# enkripsi bisa mengambilnya. Kegagalan apa pun keluar nonzero.
# Pakai: ./scripts/backup_host.sh [label]
set -eu
cd "$(dirname "$0")/.."
LABEL="${1:-harian}"

if [ -z "${MIKHMON_VPN_ENABLED:-}" ] && [ -f .env ]; then
  MIKHMON_VPN_ENABLED="$(grep -E '^MIKHMON_VPN_ENABLED=' .env | tail -n 1 | cut -d= -f2- || true)"
fi
COMPOSE="docker compose"
if [ "${MIKHMON_VPN_ENABLED:-0}" = "1" ]; then
  COMPOSE="docker compose -f docker-compose.yml -f docker-compose.vpn.yml"
fi

OUT="$($COMPOSE exec -T mikhmon php scripts/backup.php --label="$LABEL")"
echo "$OUT"
BACKUP_PATH="$(printf '%s\n' "$OUT" | sed -n 's/^BACKUP_PATH=//p' | tail -n 1)"
test -n "$BACKUP_PATH"
$COMPOSE exec -T mikhmon php scripts/restore.php --verify "$BACKUP_PATH"
mkdir -p backups
$COMPOSE cp "mikhmon:$BACKUP_PATH" "backups/$(basename "$BACKUP_PATH")"
echo "BACKUP_HOST_PATH=backups/$(basename "$BACKUP_PATH")"
echo "Lanjut enkripsi dan kirim: ./scripts/backup_offsite.sh backups/$(basename "$BACKUP_PATH")"
