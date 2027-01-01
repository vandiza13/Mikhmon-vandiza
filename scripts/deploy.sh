#!/usr/bin/env sh
# Deploy Mikhmon. Profil compose dipilih scripts/compose_profile.sh
# dari MIKHMON_ENV, MIKHMON_VPN_ENABLED, dan MIKHMON_DEPLOY_PROFILE.
# Production Vandiza-server-02 wajib profil production-vpn plus
# MIKHMON_PRODUCTION_COMPOSE_OVERRIDE, staging memakai staging-vpn.
# Pakai: ./scripts/deploy.sh
# Gerbang: backup sebelum deploy gagal tertutup bila aplikasi sudah ada,
# antrean ditahan selama deploy, tag image per commit, smoke test, dan
# rollback otomatis ke image sebelumnya bila smoke gagal. Skrip ini tidak
# membeli host, tidak mengubah DNS, dan tidak menyentuh layanan lain.
set -eu
cd "$(dirname "$0")/.."
test -f .env
STATE_DIR="deploy-state"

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
export MIKHMON_PORT

if grep -Eq '^(MIKHMON_ADMIN_PASSWORD|MIKHMON_APP_KEY|MIKHMON_VPN_AGENT_TOKEN)=ganti-' .env; then
  echo "Deploy ditolak: secret contoh di .env belum diganti." >&2
  exit 1
fi
if [ "$(env_value MIKHMON_ENV)" = "production" ] && [ "$(env_value MIKHMON_BASE_URL)" != "https://mikhmon.vandiza.com" ]; then
  echo "Deploy ditolak: MIKHMON_BASE_URL production wajib persis https://mikhmon.vandiza.com agar tautan verifikasi dan reset tidak bisa diarahkan ke domain lain." >&2
  exit 1
fi
if [ "$(env_value MIKHMON_ENV)" = "production" ] && [ -z "$(env_value MIKHMON_TRUSTED_PROXIES)" ]; then
  echo "Deploy ditolak: MIKHMON_TRUSTED_PROXIES production wajib diisi eksplisit, contoh 172.30.77.1/32,127.0.0.1/32,::1/128. Konfigurasi lama MIKHMON_TRUST_PROXY tidak lagi dipercaya." >&2
  exit 1
fi
case "$(env_value MIKHMON_TRUSTED_PROXIES)" in
  *0.0.0.0/0*|*::/0*)
    echo "Deploy ditolak: MIKHMON_TRUSTED_PROXIES tidak boleh mempercayai semua alamat." >&2
    exit 1
    ;;
esac
if [ -z "${MIKHMON_ADMIN_ACCESS_MODE:-}" ]; then
  MIKHMON_ADMIN_ACCESS_MODE="$(env_value MIKHMON_ADMIN_ACCESS_MODE)"
fi
ADMIN_ACCESS_MODE="$(printf '%s' "$MIKHMON_ADMIN_ACCESS_MODE" | tr '[:upper:]' '[:lower:]')"
case "$ADMIN_ACCESS_MODE" in
  ""|totp)
    ;;
  off)
    echo "Peringatan: MIKHMON_ADMIN_ACCESS_MODE=off adalah mode darurat tanpa TOTP admin. Kembalikan ke totp sesudah masalah selesai." >&2
    ;;
  *)
    echo "Deploy ditolak: MIKHMON_ADMIN_ACCESS_MODE hanya boleh totp untuk mode normal atau off untuk darurat." >&2
    exit 1
    ;;
esac
GOOGLE_CLIENT_ID="$(env_value MIKHMON_GOOGLE_CLIENT_ID)"
GOOGLE_CLIENT_SECRET="$(env_value MIKHMON_GOOGLE_CLIENT_SECRET)"
if [ -z "$GOOGLE_CLIENT_ID" ] && [ -z "$GOOGLE_CLIENT_SECRET" ]; then
  echo "Peringatan: login Google belum aktif karena client ID dan client secret kosong. Tombol Google tidak tampil dan login email kata sandi tetap berjalan." >&2
elif [ -z "$GOOGLE_CLIENT_ID" ] || [ -z "$GOOGLE_CLIENT_SECRET" ]; then
  echo "Deploy ditolak: MIKHMON_GOOGLE_CLIENT_ID dan MIKHMON_GOOGLE_CLIENT_SECRET wajib sama sama kosong untuk nonaktif aman, atau sama sama terisi untuk aktif." >&2
  exit 1
else
  case "$GOOGLE_CLIENT_ID" in
    *.apps.googleusercontent.com) ;;
    *)
      echo "Deploy ditolak: MIKHMON_GOOGLE_CLIENT_ID tidak berbentuk client ID Google Web application." >&2
      exit 1
      ;;
  esac
  case "$GOOGLE_CLIENT_SECRET" in
    ganti-*|*" "*)
      echo "Deploy ditolak: MIKHMON_GOOGLE_CLIENT_SECRET masih contoh atau mengandung spasi." >&2
      exit 1
      ;;
  esac
  if [ "${#GOOGLE_CLIENT_SECRET}" -lt 10 ]; then
    echo "Deploy ditolak: MIKHMON_GOOGLE_CLIENT_SECRET terlalu pendek." >&2
    exit 1
  fi
fi
unset GOOGLE_CLIENT_SECRET

if [ "$(env_value MIKHMON_ENV)" = "production" ] && [ -z "$(env_value MIKHMON_SMTP_HOST)" ]; then
  echo "Peringatan: SMTP masih kosong. Email verifikasi, reset, dan notifikasi belum bisa terkirim, akun baru tidak bisa mengaktifkan trial." >&2
fi

# Tag image per commit agar image lama tidak tertimpa dan rollback nyata.
VERSION="$(cat VERSION)"
GIT_COMMIT="tidak tercatat"
if command -v git >/dev/null 2>&1 && git rev-parse --short=12 HEAD >/dev/null 2>&1; then
  GIT_COMMIT="$(git rev-parse --short=12 HEAD)"
fi
if [ -z "${MIKHMON_IMAGE_TAG:-}" ]; then
  if [ "$GIT_COMMIT" != "tidak tercatat" ]; then
    MIKHMON_IMAGE_TAG="${VERSION}-${GIT_COMMIT}"
  else
    MIKHMON_IMAGE_TAG="$(env_value MIKHMON_IMAGE_TAG)"
    MIKHMON_IMAGE_TAG="${MIKHMON_IMAGE_TAG:-$VERSION}"
  fi
fi
export MIKHMON_IMAGE_TAG
export MIKHMON_GIT_COMMIT="$GIT_COMMIT"
echo "Deploy versi $VERSION commit $GIT_COMMIT image mikhmon-vandiza:$MIKHMON_IMAGE_TAG"

# Profil compose satu pintu. Production tanpa profil production-vpn
# dan override server berhenti di sini, sebelum container disentuh,
# agar topologi staging tidak terpasang di Vandiza-server-02.
. ./scripts/compose_profile.sh
mikhmon_resolve_compose
echo "Profil deploy: $MIKHMON_DEPLOY_PROFILE_RESOLVED"
echo "Compose: $COMPOSE"
$COMPOSE config --quiet
mikhmon_check_production_topology

# Render wajib benar benar memakai tag image deploy ini. Override server
# yang menghardcode image lama membuat build menimpa tag lama dan
# rollback mustahil, jadi keadaan itu ditolak sebelum container disentuh.
if ! $COMPOSE config --images | grep -qx "mikhmon-vandiza:$MIKHMON_IMAGE_TAG"; then
  echo "Deploy ditolak: render compose tidak memakai mikhmon-vandiza:$MIKHMON_IMAGE_TAG." >&2
  echo "Periksa baris image di override production, wajib mikhmon-vandiza:\${MIKHMON_IMAGE_TAG:-tag-berjalan}." >&2
  $COMPOSE config --images >&2
  exit 1
fi

# Backup luar server harus segar sebelum deploy. Basi bukan penolak
# deploy darurat, tetapi peringatan keras dan jalankan backup_host.sh.
OFFSITE_MARKER="backups-offsite/.last-offsite-success"
if [ -f "$OFFSITE_MARKER" ]; then
  OFFSITE_AGE_H=$(( ($(date +%s) - $(stat -c %Y "$OFFSITE_MARKER")) / 3600 ))
  echo "Backup luar server terakhir ${OFFSITE_AGE_H} jam lalu."
  if [ "$OFFSITE_AGE_H" -gt 26 ]; then
    echo "Peringatan keras: backup luar server basi, jalankan ./scripts/backup_host.sh predeploy." >&2
  fi
else
  echo "Peringatan keras: belum ada penanda backup luar server, jalankan ./scripts/backup_host.sh predeploy." >&2
fi

HOLD_OURS=0
release_hold() {
  if [ "$HOLD_OURS" = "1" ]; then
    $COMPOSE exec -T mikhmon php scripts/queue_hold.php off || true
    HOLD_OURS=0
  fi
}
trap release_hold EXIT INT TERM

# Catat image yang sedang berjalan untuk rollback.
PREV_TAG=""
PREV_ID=""
RUNNING="$($COMPOSE ps --status running -q mikhmon || true)"
EXISTING="$($COMPOSE ps -aq mikhmon || true)"
BACKUP_PATH=""
if [ -n "$RUNNING" ]; then
  PREV_ID="$(docker inspect -f '{{.Image}}' "$RUNNING")"
  PREV_IMAGE="$(docker inspect -f '{{.Config.Image}}' "$RUNNING")"
  case "$PREV_IMAGE" in
    *@*) PREV_TAG="" ;;
    *:*) PREV_TAG="${PREV_IMAGE##*:}" ;;
    *) PREV_TAG="" ;;
  esac
  echo "Image berjalan sekarang: $PREV_IMAGE ($PREV_ID)"
  if $COMPOSE exec -T mikhmon php scripts/queue_hold.php status >/dev/null 2>&1; then
    echo "Antrean sudah ditahan sebelum deploy, tahan itu tidak dilepas script ini."
  else
    $COMPOSE exec -T mikhmon php scripts/queue_hold.php on deploy
    HOLD_OURS=1
  fi
  # Backup gagal tertutup. Tidak ada jalan lanjut tanpa backup terverifikasi.
  echo "Backup sebelum deploy, kegagalan menghentikan deploy."
  BACKUP_OUT="$($COMPOSE exec -T mikhmon php scripts/backup.php --label=deploy)"
  echo "$BACKUP_OUT"
  BACKUP_PATH="$(printf '%s\n' "$BACKUP_OUT" | sed -n 's/^BACKUP_PATH=//p' | tail -n 1)"
  if [ -z "$BACKUP_PATH" ]; then
    echo "Deploy ditolak: backup tidak melaporkan BACKUP_PATH." >&2
    exit 1
  fi
  $COMPOSE exec -T mikhmon php scripts/restore.php --verify "$BACKUP_PATH"
elif [ -n "$EXISTING" ]; then
  if [ "${MIKHMON_DEPLOY_ALLOW_NO_BACKUP:-0}" != "1" ]; then
    echo "Deploy ditolak: container aplikasi ada tetapi tidak berjalan, backup tidak bisa dibuktikan." >&2
    echo "Nyalakan aplikasi lama lalu ulangi, atau tetapkan MIKHMON_DEPLOY_ALLOW_NO_BACKUP=1 hanya untuk pemasangan pertama yang benar benar kosong." >&2
    exit 1
  fi
  echo "Peringatan: deploy tanpa backup atas izin eksplisit MIKHMON_DEPLOY_ALLOW_NO_BACKUP=1." >&2
else
  echo "Pemasangan pertama, belum ada container aplikasi, backup belum diperlukan."
fi

if [ "${MIKHMON_VPN_ENABLED:-0}" = "1" ]; then
  $COMPOSE build mikhmon worker vpn-agent
  $COMPOSE up -d vpn-agent mikhmon worker
else
  $COMPOSE build mikhmon worker
  $COMPOSE up -d mikhmon worker
fi
NEW_ID="$(docker image inspect -f '{{.Id}}' "mikhmon-vandiza:$MIKHMON_IMAGE_TAG")"
echo "Image baru: mikhmon-vandiza:$MIKHMON_IMAGE_TAG ($NEW_ID)"

export MIKHMON_EXPECTED_VERSION="$VERSION"
if ./scripts/smoke.sh; then
  mkdir -p "$STATE_DIR"
  if [ -n "$PREV_TAG" ]; then
    printf 'IMAGE_TAG=%s\nIMAGE_ID=%s\nBACKUP_PATH=%s\nAT=%s\n' \
      "$PREV_TAG" "$PREV_ID" "$BACKUP_PATH" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$STATE_DIR/previous.env.tmp"
    mv "$STATE_DIR/previous.env.tmp" "$STATE_DIR/previous.env"
  fi
  printf 'IMAGE_TAG=%s\nIMAGE_ID=%s\nGIT_COMMIT=%s\nVERSION=%s\nBACKUP_PATH=%s\nAT=%s\n' \
    "$MIKHMON_IMAGE_TAG" "$NEW_ID" "$GIT_COMMIT" "$VERSION" "$BACKUP_PATH" \
    "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$STATE_DIR/current.env.tmp"
  mv "$STATE_DIR/current.env.tmp" "$STATE_DIR/current.env"
  release_hold
  trap - EXIT INT TERM
  echo "Deploy sehat di http://127.0.0.1:${MIKHMON_PORT}/readyz"
  $COMPOSE ps
  exit 0
fi

echo "Smoke test deploy gagal." >&2
$COMPOSE ps >&2 || true
$COMPOSE logs --tail=80 mikhmon worker >&2 || true

if [ "${MIKHMON_DEPLOY_AUTO_ROLLBACK:-1}" = "1" ] && [ -n "$PREV_TAG" ] \
   && [ "$PREV_TAG" != "$MIKHMON_IMAGE_TAG" ] \
   && docker image inspect "mikhmon-vandiza:$PREV_TAG" >/dev/null 2>&1; then
  echo "Rollback otomatis ke mikhmon-vandiza:$PREV_TAG" >&2
  export MIKHMON_IMAGE_TAG="$PREV_TAG"
  unset MIKHMON_EXPECTED_VERSION
  if [ "${MIKHMON_VPN_ENABLED:-0}" = "1" ]; then
    $COMPOSE up -d vpn-agent mikhmon worker
  else
    $COMPOSE up -d mikhmon worker
  fi
  if ./scripts/smoke.sh; then
    release_hold
    trap - EXIT INT TERM
    echo "Rollback otomatis sehat pada image lama. Deploy dinyatakan gagal." >&2
  else
    HOLD_OURS=0
    trap - EXIT INT TERM
    echo "Rollback otomatis juga belum sehat. Antrean dibiarkan ditahan, periksa manual sekarang." >&2
  fi
else
  HOLD_OURS=0
  trap - EXIT INT TERM
  echo "Tidak ada image lama untuk rollback otomatis. Antrean dibiarkan ditahan bila tadi dipasang script ini." >&2
fi
exit 1
