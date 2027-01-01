#!/usr/bin/env sh
# Backup lengkap Mikhmon dari host, lalu enkripsi dan kirim keluar server.
# Pakai: ./scripts/backup_host.sh [label]
#
# Bundle yang dibuat berisi semua yang dibutuhkan pemulihan:
#   app-backup/backup-...  database pusat dan tenant, QR statis, bukti
#                          pembayaran, manifest v2 dari backup.php
#   vpn-state/             state agent VPN, kunci hub dan CA OpenVPN,
#                          desired state, material tenant, tanpa socket
#   host/.env              environment production termasuk MIKHMON_APP_KEY
#   host/docker-compose.production.yml  override production server
#   host/deploy-state/     catatan image deploy dan rollback bila ada
#   host/systemd/          unit proxy dan firewall production bila terbaca
#   bundle-manifest.txt    label, profil, waktu, dan daftar isi
#   SHA256SUMS, COMPLETE   checksum seluruh bundle
#
# Plaintext bundle hanya hidup di folder sementara mode 700 dan dihapus
# sesudah enkripsi. Di host hanya tertinggal arsip terenkripsi di
# backups-offsite dan backup aplikasi di volume yang mengikuti retensi
# backup.php. Kegagalan apa pun keluar nonzero, termasuk tujuan offsite
# yang belum dikonfigurasi, supaya timer dan monitoring melihatnya.
set -eu
cd "$(dirname "$0")/.."
LABEL="${1:-harian}"
LABEL="$(printf '%s' "$LABEL" | tr -cd 'A-Za-z0-9_-')"
LABEL="${LABEL:-harian}"

. ./scripts/compose_profile.sh
mikhmon_load_host_env
mikhmon_resolve_compose
echo "Profil backup: $MIKHMON_DEPLOY_PROFILE_RESOLVED"

OUT="$($COMPOSE exec -T mikhmon php scripts/backup.php --label="$LABEL")"
echo "$OUT"
BACKUP_PATH="$(printf '%s\n' "$OUT" | sed -n 's/^BACKUP_PATH=//p' | tail -n 1)"
test -n "$BACKUP_PATH"
$COMPOSE exec -T mikhmon php scripts/restore.php --verify "$BACKUP_PATH"

umask 077
WORK="$(mktemp -d)"
chmod 700 "$WORK"
trap 'rm -rf "$WORK"' EXIT INT TERM
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
BUNDLE_NAME="mikhmon-bundle-${STAMP}-${LABEL}"
BUNDLE="$WORK/$BUNDLE_NAME"
mkdir -p "$BUNDLE/app-backup" "$BUNDLE/host" "$BUNDLE/vpn-state"
chmod 700 "$BUNDLE"

$COMPOSE cp "mikhmon:$BACKUP_PATH" "$BUNDLE/app-backup/$(basename "$BACKUP_PATH")"

# State agent VPN. Profil production-vpn wajib punya agent, snapshot
# gagal berarti bundle tidak lengkap dan backup dinyatakan gagal.
if [ "$MIKHMON_DEPLOY_PROFILE_RESOLVED" = "production-vpn" ] \
   || [ "$MIKHMON_DEPLOY_PROFILE_RESOLVED" = "staging-vpn" ]; then
  AGENT_ID="$($COMPOSE ps --status running -q vpn-agent || true)"
  if [ -z "$AGENT_ID" ]; then
    echo "Backup ditolak: container vpn-agent tidak berjalan, state VPN tidak bisa disnapshot." >&2
    exit 1
  fi
  docker exec "$AGENT_ID" tar -cf - -C /var/lib/mikhmon-vpn \
    --exclude='./openvpn-management.sock' . > "$WORK/vpn-state.tar"
  tar -xf "$WORK/vpn-state.tar" -C "$BUNDLE/vpn-state"
  rm -f "$WORK/vpn-state.tar"
  for wajib in hub.key desired.json; do
    if [ ! -f "$BUNDLE/vpn-state/$wajib" ]; then
      echo "Backup ditolak: state VPN tidak memuat $wajib." >&2
      exit 1
    fi
  done
else
  echo "Profil tanpa VPN, state agent dilewati." > "$BUNDLE/vpn-state/TIDAK-ADA-VPN.txt"
fi

# Environment dan override server. .env memuat MIKHMON_APP_KEY, tanpa
# kunci yang sama secret router dan VPN di database tidak bisa dibuka.
test -f .env
cp .env "$BUNDLE/host/.env"
chmod 600 "$BUNDLE/host/.env"
if [ -n "${MIKHMON_PRODUCTION_COMPOSE_OVERRIDE_RESOLVED:-}" ] \
   && [ -f "$MIKHMON_PRODUCTION_COMPOSE_OVERRIDE_RESOLVED" ]; then
  cp "$MIKHMON_PRODUCTION_COMPOSE_OVERRIDE_RESOLVED" \
     "$BUNDLE/host/$(basename "$MIKHMON_PRODUCTION_COMPOSE_OVERRIDE_RESOLVED")"
  chmod 600 "$BUNDLE/host/$(basename "$MIKHMON_PRODUCTION_COMPOSE_OVERRIDE_RESOLVED")"
fi
if [ -d deploy-state ]; then
  mkdir -p "$BUNDLE/host/deploy-state"
  cp deploy-state/*.env "$BUNDLE/host/deploy-state/" 2>/dev/null || true
fi
for unit in mikhmon-production-proxy.service mikhmon-production-firewall.service; do
  if [ -r "/etc/systemd/system/$unit" ]; then
    mkdir -p "$BUNDLE/host/systemd"
    cp "/etc/systemd/system/$unit" "$BUNDLE/host/systemd/$unit"
  fi
done

IMAGE_TAG="$(grep -E '^MIKHMON_IMAGE_TAG=' .env | tail -n 1 | cut -d= -f2- || true)"
{
  echo "bundle=$BUNDLE_NAME"
  echo "created_at=$STAMP"
  echo "label=$LABEL"
  echo "profile=$MIKHMON_DEPLOY_PROFILE_RESOLVED"
  echo "image_tag=${IMAGE_TAG:-tidak tercatat}"
  echo "app_backup=app-backup/$(basename "$BACKUP_PATH")"
  echo "isi:"
  ( cd "$BUNDLE" && find . -type f | sort | sed 's|^\./|  |' )
} > "$BUNDLE/bundle-manifest.txt"
chmod 600 "$BUNDLE/bundle-manifest.txt"

( cd "$BUNDLE" && find . -type f ! -path ./SHA256SUMS ! -path ./COMPLETE -print0 \
    | sort -z | xargs -0 sha256sum > SHA256SUMS )
chmod 600 "$BUNDLE/SHA256SUMS"
date -u +%Y-%m-%dT%H:%M:%SZ > "$BUNDLE/COMPLETE"
chmod 600 "$BUNDLE/COMPLETE"
( cd "$BUNDLE" && sha256sum -c SHA256SUMS >/dev/null )
echo "Bundle lengkap terverifikasi: $BUNDLE_NAME"

./scripts/backup_offsite.sh "$BUNDLE"
echo "BACKUP_BUNDLE=$BUNDLE_NAME"
