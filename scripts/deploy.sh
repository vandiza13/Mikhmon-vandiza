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
  grep -E "^$1=" .env | tail -n 1 | cut -d= -f2- | tr -d '\r' || true
}

# Normalisasi MIKHMON_ENV konsisten dengan app_env(): kosong, kapital, atau
# tidak dikenal diperlakukan sebagai production (fail-closed).
RAW_ENV="${MIKHMON_ENV:-$(env_value MIKHMON_ENV)}"
MIKHMON_ENV_NORMALIZED="$(printf '%s' "$RAW_ENV" | tr '[:upper:]' '[:lower:]' | tr -d ' \t\r')"
IS_PRODUCTION=1
case "$MIKHMON_ENV_NORMALIZED" in
  staging|testing) IS_PRODUCTION=0 ;;
esac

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
if [ "$IS_PRODUCTION" = "1" ] && [ "$(env_value MIKHMON_BASE_URL)" != "https://mikhmon.vandiza.com" ]; then
  echo "Deploy ditolak: MIKHMON_BASE_URL production wajib persis https://mikhmon.vandiza.com agar tautan verifikasi dan reset tidak bisa diarahkan ke domain lain." >&2
  exit 1
fi
if [ "$IS_PRODUCTION" = "1" ] && [ -z "$(env_value MIKHMON_TRUSTED_PROXIES)" ]; then
  echo "Deploy ditolak: MIKHMON_TRUSTED_PROXIES production wajib diisi eksplisit, contoh 172.30.77.1/32,127.0.0.1/32,::1/128. Konfigurasi lama MIKHMON_TRUST_PROXY tidak lagi dipercaya." >&2
  exit 1
fi
# MIKHMON_OWN_IPS wajib pada production agar alamat host sendiri
# ditolak sebagai tujuan router.
if [ "$IS_PRODUCTION" = "1" ]; then
  if [ -z "$(printf '%s' "$(env_value MIKHMON_OWN_IPS)" | tr -d ' \t\r,')" ]; then
    echo "Deploy ditolak: MIKHMON_OWN_IPS production wajib diisi IP publik dan internal host sendiri, pisah koma tanpa CIDR, agar alamat host sendiri ditolak sebagai tujuan router." >&2
    exit 1
  fi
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
ADMIN_ACCESS_MODE="$(printf '%s' "$MIKHMON_ADMIN_ACCESS_MODE" | tr '[:upper:]' '[:lower:]' | tr -d ' \t\r')"
ADMIN_EMERGENCY_OFF="${MIKHMON_ADMIN_ACCESS_EMERGENCY_OFF:-$(env_value MIKHMON_ADMIN_ACCESS_EMERGENCY_OFF)}"
case "$ADMIN_ACCESS_MODE" in
  ""|totp)
    ;;
  off)
    if [ "$IS_PRODUCTION" = "1" ] && [ "$ADMIN_EMERGENCY_OFF" != "1" ]; then
      echo "Deploy ditolak: MIKHMON_ADMIN_ACCESS_MODE=off pada production mewajibkan MIKHMON_ADMIN_ACCESS_EMERGENCY_OFF=1." >&2
      exit 1
    fi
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

if [ "$IS_PRODUCTION" = "1" ] && [ -z "$(env_value MIKHMON_SMTP_HOST)" ]; then
  echo "Peringatan: SMTP masih kosong. Email verifikasi, reset, dan notifikasi belum bisa terkirim, akun baru tidak bisa mengaktifkan trial." >&2
fi

# Tag image per commit agar image lama tidak tertimpa dan rollback nyata.
# Folder production bukan git, jadi commit tidak boleh ditebak dari
# folder itu. Production wajib bukti commit eksplisit dari operator
# atau pipeline: MIKHMON_GIT_COMMIT berbentuk hex 7 sampai 40, atau
# berkas .git-commit di folder deploy berisi commit yang sama.
# Tanpa bukti itu deploy gagal tertutup sebelum container disentuh,
# supaya image yang berjalan selalu bisa ditelusur ke commitnya.
VERSION="$(cat VERSION)"
GIT_COMMIT=""
if [ -n "${MIKHMON_GIT_COMMIT:-}" ]; then
  GIT_COMMIT="$MIKHMON_GIT_COMMIT"
elif [ -f .git-commit ]; then
  GIT_COMMIT="$(head -n 1 .git-commit | tr -d ' \t\r\n')"
fi
if [ -n "$GIT_COMMIT" ]; then
  case "$GIT_COMMIT" in
    *[!0-9a-fA-F]*)
      echo "Deploy ditolak: bukti commit wajib hex 7 sampai 40 karakter, dapat: $GIT_COMMIT" >&2
      exit 1
      ;;
  esac
  if [ "${#GIT_COMMIT}" -lt 7 ] || [ "${#GIT_COMMIT}" -gt 40 ]; then
    echo "Deploy ditolak: bukti commit wajib hex 7 sampai 40 karakter, dapat: $GIT_COMMIT" >&2
    exit 1
  fi
  GIT_COMMIT="$(printf '%s' "$GIT_COMMIT" | tr '[:upper:]' '[:lower:]')"
elif [ "$IS_PRODUCTION" = "1" ]; then
  echo "Deploy ditolak: production wajib bukti commit eksplisit." >&2
  echo "Isi MIKHMON_GIT_COMMIT=<hex 7-40> atau tulis commit ke berkas .git-commit di folder deploy." >&2
  echo "Folder production bukan git, commit tidak tercatat tidak boleh lagi lolos." >&2
  exit 1
elif command -v git >/dev/null 2>&1 && git rev-parse --short=12 HEAD >/dev/null 2>&1; then
  GIT_COMMIT="$(git rev-parse --short=12 HEAD)"
else
  GIT_COMMIT="tidak tercatat"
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
if [ "${MIKHMON_VPN_ENABLED:-0}" = "1" ] \
   && ! $COMPOSE config --images | grep -qx "mikhmon-vpn-agent:$MIKHMON_IMAGE_TAG"; then
  echo "Deploy ditolak: render compose tidak memakai mikhmon-vpn-agent:$MIKHMON_IMAGE_TAG." >&2
  echo "Image agent wajib satu tag deploy dengan aplikasi agar rollback memulihkan keduanya." >&2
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
PREV_AGENT_TAG=""
PREV_AGENT_ID=""
PREV_GIT_COMMIT=""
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
  # Rollback wajib lengkap sebelum build menimpa tag apa pun. Image
  # aplikasi lama dan image agent lama sama sama ditag dengan tag
  # sebelumnya dan dibuktikan ada. Agent lama yang tagnya production
  # atau tag berjalan yang sama akan tertimpa build, jadi id agent
  # yang sedang berjalan ditag ulang ke tag sebelumnya di sini.
  # Bila salah satu tidak bisa dibuktikan, deploy gagal tertutup.
  if [ -z "$PREV_TAG" ]; then
    echo "Deploy ditolak: image aplikasi berjalan tidak bertag, rollback tidak bisa dicatat." >&2
    exit 1
  fi
  if [ "$PREV_TAG" = "$MIKHMON_IMAGE_TAG" ]; then
    echo "Deploy ditolak: tag deploy sama dengan tag berjalan $PREV_TAG, build akan menimpa image rollback." >&2
    echo "Pakai tag commit baru atau tetapkan MIKHMON_IMAGE_TAG berbeda." >&2
    exit 1
  fi
  if ! docker image inspect "mikhmon-vandiza:$PREV_TAG" >/dev/null 2>&1 \
     || [ "$(docker image inspect -f '{{.Id}}' "mikhmon-vandiza:$PREV_TAG")" != "$PREV_ID" ]; then
    docker tag "$PREV_ID" "mikhmon-vandiza:$PREV_TAG"
  fi
  if [ "$(docker image inspect -f '{{.Id}}' "mikhmon-vandiza:$PREV_TAG")" != "$PREV_ID" ]; then
    echo "Deploy ditolak: image rollback aplikasi mikhmon-vandiza:$PREV_TAG tidak terbukti." >&2
    exit 1
  fi
  if [ -f "$STATE_DIR/current.env" ]; then
    PREV_GIT_COMMIT="$(grep -E '^GIT_COMMIT=' "$STATE_DIR/current.env" | tail -n 1 | cut -d= -f2- || true)"
  fi
  if [ "${MIKHMON_VPN_ENABLED:-0}" = "1" ]; then
    AGENT_RUNNING="$($COMPOSE ps --status running -q vpn-agent || true)"
    if [ -z "$AGENT_RUNNING" ]; then
      echo "Deploy ditolak: vpn-agent tidak berjalan, image agent sebelumnya tidak bisa dicatat dan rollback tidak lengkap." >&2
      exit 1
    fi
    PREV_AGENT_ID="$(docker inspect -f '{{.Image}}' "$AGENT_RUNNING")"
    PREV_AGENT_IMAGE="$(docker inspect -f '{{.Config.Image}}' "$AGENT_RUNNING")"
    PREV_AGENT_TAG="$PREV_TAG"
    echo "Image agent berjalan sekarang: $PREV_AGENT_IMAGE ($PREV_AGENT_ID)"
    docker tag "$PREV_AGENT_ID" "mikhmon-vpn-agent:$PREV_AGENT_TAG"
    if ! docker image inspect "mikhmon-vpn-agent:$PREV_AGENT_TAG" >/dev/null 2>&1 \
       || [ "$(docker image inspect -f '{{.Id}}' "mikhmon-vpn-agent:$PREV_AGENT_TAG")" != "$PREV_AGENT_ID" ]; then
      echo "Deploy ditolak: image rollback agent mikhmon-vpn-agent:$PREV_AGENT_TAG tidak terbukti ada." >&2
      exit 1
    fi
    echo "Image rollback agent terbukti: mikhmon-vpn-agent:$PREV_AGENT_TAG ($PREV_AGENT_ID)"
  fi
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
  NEW_AGENT_ID=""
  if [ "${MIKHMON_VPN_ENABLED:-0}" = "1" ]; then
    NEW_AGENT_ID="$(docker image inspect -f '{{.Id}}' "mikhmon-vpn-agent:$MIKHMON_IMAGE_TAG")"
  fi
  if [ -n "$PREV_TAG" ]; then
    printf 'IMAGE_TAG=%s\nIMAGE_ID=%s\nAGENT_IMAGE_TAG=%s\nAGENT_IMAGE_ID=%s\nGIT_COMMIT=%s\nBACKUP_PATH=%s\nAT=%s\n' \
      "$PREV_TAG" "$PREV_ID" "$PREV_AGENT_TAG" "$PREV_AGENT_ID" "$PREV_GIT_COMMIT" "$BACKUP_PATH" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$STATE_DIR/previous.env.tmp"
    mv "$STATE_DIR/previous.env.tmp" "$STATE_DIR/previous.env"
  fi
  printf 'IMAGE_TAG=%s\nIMAGE_ID=%s\nAGENT_IMAGE_TAG=%s\nAGENT_IMAGE_ID=%s\nGIT_COMMIT=%s\nVERSION=%s\nBACKUP_PATH=%s\nAT=%s\n' \
    "$MIKHMON_IMAGE_TAG" "$NEW_ID" "$MIKHMON_IMAGE_TAG" "$NEW_AGENT_ID" "$GIT_COMMIT" "$VERSION" "$BACKUP_PATH" \
    "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$STATE_DIR/current.env.tmp"
  mv "$STATE_DIR/current.env.tmp" "$STATE_DIR/current.env"
  # Manifest deploy satu berkas: commit bukti deploy, tag dan id
  # image aplikasi serta agent yang benar benar dipasang, dan
  # pasangan rollbacknya. Backup aplikasi juga mencatat commit ini
  # lewat MIKHMON_GIT_COMMIT container ke manifest backup.
  printf 'git_commit=%s\nversion=%s\nimage_tag=%s\nimage_id=%s\nagent_image_tag=%s\nagent_image_id=%s\nprevious_image_tag=%s\nprevious_image_id=%s\nprevious_agent_image_tag=%s\nprevious_agent_image_id=%s\nprevious_git_commit=%s\nbackup_path=%s\ndeployed_at=%s\n' \
    "$GIT_COMMIT" "$VERSION" "$MIKHMON_IMAGE_TAG" "$NEW_ID" \
    "$MIKHMON_IMAGE_TAG" "$NEW_AGENT_ID" "$PREV_TAG" "$PREV_ID" \
    "$PREV_AGENT_TAG" "$PREV_AGENT_ID" "$PREV_GIT_COMMIT" "$BACKUP_PATH" \
    "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$STATE_DIR/manifest.env.tmp"
  mv "$STATE_DIR/manifest.env.tmp" "$STATE_DIR/manifest.env"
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
   && docker image inspect "mikhmon-vandiza:$PREV_TAG" >/dev/null 2>&1 \
   && { [ "${MIKHMON_VPN_ENABLED:-0}" != "1" ] \
        || docker image inspect "mikhmon-vpn-agent:$PREV_TAG" >/dev/null 2>&1; }; then
  echo "Rollback otomatis ke mikhmon-vandiza:$PREV_TAG" >&2
  export MIKHMON_IMAGE_TAG="$PREV_TAG"
  export MIKHMON_GIT_COMMIT="${PREV_GIT_COMMIT:-tidak-tercatat}"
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
  echo "Rollback otomatis tidak lengkap, image aplikasi atau agent lama tidak ada. Antrean dibiarkan ditahan bila tadi dipasang script ini." >&2
fi
exit 1
