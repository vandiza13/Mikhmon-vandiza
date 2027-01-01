#!/usr/bin/env sh
# Rollback aplikasi ke image sebelumnya yang tercatat deploy.sh.
# Pakai: ./scripts/rollback.sh [tag-image]
# Database tidak direstore otomatis. Bila data tidak kompatibel, restore
# backup sebelum deploy ke storage baru mengikuti runbook, jangan timpa
# storage aktif. Backup keadaan sekarang wajib lulus sebelum rollback.
set -eu
cd "$(dirname "$0")/.."
test -f .env
STATE_DIR="deploy-state"

env_value() {
  grep -E "^$1=" .env | tail -n 1 | cut -d= -f2- || true
}
state_value() {
  if [ -f "$2" ]; then grep -E "^$1=" "$2" | tail -n 1 | cut -d= -f2- || true; fi
}

if [ -z "${MIKHMON_VPN_ENABLED:-}" ]; then MIKHMON_VPN_ENABLED="$(env_value MIKHMON_VPN_ENABLED)"; fi
if [ -z "${MIKHMON_PORT:-}" ]; then MIKHMON_PORT="$(env_value MIKHMON_PORT)"; fi
MIKHMON_PORT="${MIKHMON_PORT:-8323}"
export MIKHMON_PORT

TARGET_TAG="${1:-$(state_value IMAGE_TAG "$STATE_DIR/previous.env")}"
if [ -z "$TARGET_TAG" ]; then
  echo "Rollback ditolak: tidak ada tag tujuan dan deploy-state/previous.env kosong." >&2
  exit 1
fi
if ! docker image inspect "mikhmon-vandiza:$TARGET_TAG" >/dev/null 2>&1; then
  echo "Rollback ditolak: image mikhmon-vandiza:$TARGET_TAG tidak ada di host ini." >&2
  echo "Image lama tidak boleh dihapus sebelum masa rollback lewat." >&2
  exit 1
fi
TARGET_ID="$(docker image inspect -f '{{.Id}}' "mikhmon-vandiza:$TARGET_TAG")"

. ./scripts/compose_profile.sh
mikhmon_resolve_compose
echo "Profil rollback: $MIKHMON_DEPLOY_PROFILE_RESOLVED"
$COMPOSE config --quiet
mikhmon_check_production_topology
export MIKHMON_IMAGE_TAG="$TARGET_TAG"
if ! $COMPOSE config --images | grep -qx "mikhmon-vandiza:$TARGET_TAG"; then
  echo "Rollback ditolak: render compose tidak memakai mikhmon-vandiza:$TARGET_TAG." >&2
  echo "Periksa baris image di override production, wajib mengikuti MIKHMON_IMAGE_TAG." >&2
  exit 1
fi

CURRENT_TAG="$(state_value IMAGE_TAG "$STATE_DIR/current.env")"
HOLD_OURS=0
release_hold() {
  if [ "$HOLD_OURS" = "1" ]; then
    $COMPOSE exec -T mikhmon php scripts/queue_hold.php off || true
    HOLD_OURS=0
  fi
}
trap release_hold EXIT INT TERM

RUNNING="$($COMPOSE ps --status running -q mikhmon || true)"
if [ -n "$RUNNING" ]; then
  if $COMPOSE exec -T mikhmon php scripts/queue_hold.php status >/dev/null 2>&1; then
    echo "Antrean sudah ditahan sebelum rollback, tahan itu tidak dilepas script ini."
  else
    $COMPOSE exec -T mikhmon php scripts/queue_hold.php on rollback
    HOLD_OURS=1
  fi
  echo "Backup keadaan sekarang sebelum rollback, kegagalan menghentikan rollback."
  BACKUP_OUT="$($COMPOSE exec -T mikhmon php scripts/backup.php --label=before-rollback)"
  echo "$BACKUP_OUT"
  BACKUP_PATH="$(printf '%s\n' "$BACKUP_OUT" | sed -n 's/^BACKUP_PATH=//p' | tail -n 1)"
  test -n "$BACKUP_PATH"
  $COMPOSE exec -T mikhmon php scripts/restore.php --verify "$BACKUP_PATH"
else
  echo "Container aplikasi tidak berjalan, rollback tanpa backup keadaan sekarang." >&2
  echo "Pastikan ini memang pemulihan, bukan menimpa data yang belum terbackup." >&2
fi

export MIKHMON_IMAGE_TAG="$TARGET_TAG"
if [ "${MIKHMON_VPN_ENABLED:-0}" = "1" ]; then
  $COMPOSE up -d vpn-agent mikhmon worker
else
  $COMPOSE up -d mikhmon worker
fi

if ! ./scripts/smoke.sh; then
  echo "Rollback ke $TARGET_TAG belum sehat, tahan antrean dibiarkan aktif." >&2
  HOLD_OURS=0
  $COMPOSE ps >&2 || true
  $COMPOSE logs --tail=80 mikhmon worker >&2 || true
  exit 1
fi

mkdir -p "$STATE_DIR"
if [ -n "$CURRENT_TAG" ]; then
  printf 'IMAGE_TAG=%s\nAT=%s\n' "$CURRENT_TAG" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$STATE_DIR/previous.env.tmp"
  mv "$STATE_DIR/previous.env.tmp" "$STATE_DIR/previous.env"
fi
printf 'IMAGE_TAG=%s\nIMAGE_ID=%s\nAT=%s\n' "$TARGET_TAG" "$TARGET_ID" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$STATE_DIR/current.env.tmp"
mv "$STATE_DIR/current.env.tmp" "$STATE_DIR/current.env"
release_hold
trap - EXIT INT TERM
echo "Rollback sehat pada image mikhmon-vandiza:$TARGET_TAG"
$COMPOSE ps
