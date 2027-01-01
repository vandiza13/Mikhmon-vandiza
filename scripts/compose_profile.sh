#!/usr/bin/env sh
# Pemilihan profil compose Mikhmon, satu pintu untuk deploy, rollback,
# backup host, smoke, dan monitor.
#
# Topologi staging dan production berbeda dan tidak boleh tertukar:
# - staging-vpn memakai docker-compose.yml + docker-compose.vpn.yml.
#   Agent pemilik namespace jaringan, app dan worker ikut agent.
# - production-vpn memakai docker-compose.yml, override production
#   server yang tidak masuk Git, lalu docker-compose.production-vpn.yml.
#   App pemilik namespace, agent ikut app, worker alamat tetap
#   worker dan agent satu namespace app, app 172.30.77.10. Urutan berkas ini wajib.
#
# Production wajib menyebut profilnya eksplisit lewat
# MIKHMON_DEPLOY_PROFILE di .env server. Tanpa profil, atau profil
# staging pada production, script pemanggil berhenti sebelum docker
# compose menyentuh container apa pun. Ini mencegah deploy.sh lama
# memasang topologi staging di Vandiza-server-02.
#
# Cara pakai dari script lain, sesudah cd ke akar repo:
#   . ./scripts/compose_profile.sh
#   mikhmon_resolve_compose
# Hasilnya variabel COMPOSE, MIKHMON_COMPOSE, dan
# MIKHMON_DEPLOY_PROFILE_RESOLVED. Untuk pemeriksaan manual:
#   MIKHMON_COMPOSE_PROFILE_PRINT=1 ./scripts/compose_profile.sh

mikhmon_env_value() {
  # Nilai sederhana KEY=value dari .env tanpa menjalankan isinya.
  if [ -f .env ]; then
    grep -E "^$1=" .env | tail -n 1 | cut -d= -f2- || true
  fi
}

mikhmon_profile_value() {
  # Environment proses menang atas .env agar operator bisa menimpa
  # sadar untuk satu perintah, nilai kosong berarti ambil dari .env.
  eval "printf %s \"\${$1:-}\""
  eval "if [ -z \"\${$1:-}\" ]; then mikhmon_env_value $1; fi"
}

mikhmon_compose_fail() {
  echo "Deploy ditolak: $1" >&2
  return 1
}

mikhmon_resolve_compose() {
  MIKHMON_ENV_RESOLVED="$(mikhmon_profile_value MIKHMON_ENV)"
  MIKHMON_ENV_RESOLVED="${MIKHMON_ENV_RESOLVED:-production}"
  MIKHMON_VPN_ENABLED_RESOLVED="$(mikhmon_profile_value MIKHMON_VPN_ENABLED)"
  MIKHMON_DEPLOY_PROFILE_RESOLVED="$(mikhmon_profile_value MIKHMON_DEPLOY_PROFILE)"
  MIKHMON_PRODUCTION_COMPOSE_OVERRIDE_RESOLVED="$(mikhmon_profile_value MIKHMON_PRODUCTION_COMPOSE_OVERRIDE)"
  COMPOSE=""

  if [ "$MIKHMON_ENV_RESOLVED" = "production" ]; then
    if [ "$MIKHMON_VPN_ENABLED_RESOLVED" = "1" ]; then
      if [ "$MIKHMON_DEPLOY_PROFILE_RESOLVED" != "production-vpn" ]; then
        mikhmon_compose_fail "MIKHMON_ENV=production dengan VPN wajib MIKHMON_DEPLOY_PROFILE=production-vpn di .env server. Profil kosong atau staging-vpn ditolak agar topologi staging tidak terpasang di production."
        return 1
      fi
      if [ -z "$MIKHMON_PRODUCTION_COMPOSE_OVERRIDE_RESOLVED" ]; then
        mikhmon_compose_fail "profil production-vpn wajib MIKHMON_PRODUCTION_COMPOSE_OVERRIDE menunjuk berkas override production server, contoh /opt/mikhmon-vandiza/docker-compose.production-server.yml. Override itu memuat jaringan internal, egress, alamat tetap app dan worker, serta proxy loopback, dan tidak masuk Git."
        return 1
      fi
      case "$MIKHMON_PRODUCTION_COMPOSE_OVERRIDE_RESOLVED" in
        docker-compose.yml|./docker-compose.yml|docker-compose.vpn.yml|./docker-compose.vpn.yml|docker-compose.production-vpn.yml|./docker-compose.production-vpn.yml)
          mikhmon_compose_fail "MIKHMON_PRODUCTION_COMPOSE_OVERRIDE tidak boleh berkas compose repo sendiri, wajib override production server yang terpisah."
          return 1
          ;;
      esac
      if [ ! -f "$MIKHMON_PRODUCTION_COMPOSE_OVERRIDE_RESOLVED" ]; then
        mikhmon_compose_fail "berkas override production tidak ditemukan: $MIKHMON_PRODUCTION_COMPOSE_OVERRIDE_RESOLVED"
        return 1
      fi
      COMPOSE="docker compose -f docker-compose.yml -f $MIKHMON_PRODUCTION_COMPOSE_OVERRIDE_RESOLVED -f docker-compose.production-vpn.yml"
    else
      if [ "$MIKHMON_DEPLOY_PROFILE_RESOLVED" != "production-no-vpn" ]; then
        mikhmon_compose_fail "MIKHMON_ENV=production tanpa VPN wajib MIKHMON_DEPLOY_PROFILE=production-no-vpn secara eksplisit, agar mematikan VPN tidak terjadi karena salah konfigurasi."
        return 1
      fi
      COMPOSE="docker compose -f docker-compose.yml"
    fi
  else
    case "$MIKHMON_DEPLOY_PROFILE_RESOLVED" in
      production-vpn|production-no-vpn)
        mikhmon_compose_fail "profil $MIKHMON_DEPLOY_PROFILE_RESOLVED hanya untuk MIKHMON_ENV=production, lingkungan sekarang $MIKHMON_ENV_RESOLVED."
        return 1
        ;;
    esac
    if [ "$MIKHMON_VPN_ENABLED_RESOLVED" = "1" ]; then
      case "$MIKHMON_DEPLOY_PROFILE_RESOLVED" in
        ""|staging-vpn) ;;
        *)
          mikhmon_compose_fail "profil deploy tidak dikenal untuk staging VPN: $MIKHMON_DEPLOY_PROFILE_RESOLVED. Pakai staging-vpn."
          return 1
          ;;
      esac
      MIKHMON_DEPLOY_PROFILE_RESOLVED="staging-vpn"
      COMPOSE="docker compose -f docker-compose.yml -f docker-compose.vpn.yml"
    else
      case "$MIKHMON_DEPLOY_PROFILE_RESOLVED" in
        ""|staging-no-vpn|local) ;;
        *)
          mikhmon_compose_fail "profil deploy tidak dikenal tanpa VPN: $MIKHMON_DEPLOY_PROFILE_RESOLVED. Pakai staging-no-vpn."
          return 1
          ;;
      esac
      MIKHMON_DEPLOY_PROFILE_RESOLVED="staging-no-vpn"
      COMPOSE="docker compose -f docker-compose.yml"
    fi
  fi

  MIKHMON_COMPOSE="$COMPOSE"
  export MIKHMON_COMPOSE MIKHMON_DEPLOY_PROFILE_RESOLVED
}

# Pemeriksaan topologi hasil render compose untuk production-vpn.
# Dipanggil deploy dan rollback sesudah config dirender, sebelum
# build atau up. Menolak render yang masih berbau staging atau yang
# override servernya tidak memuat alamat tetap production.
mikhmon_check_production_topology() {
  if [ "$MIKHMON_DEPLOY_PROFILE_RESOLVED" != "production-vpn" ]; then
    return 0
  fi
  rendered="$($COMPOSE config 2>/dev/null)" || {
    mikhmon_compose_fail "docker compose config profil production-vpn gagal dirender."
    return 1
  }
  for needle in "network_mode: service:mikhmon" "172.30.77.10" "51820" "1195" "mikhmon-production_vpn_state"; do
    case "$rendered" in
      *"$needle"*) ;;
      *)
        mikhmon_compose_fail "render compose production-vpn tidak memuat $needle. Override production server belum lengkap, deploy dihentikan sebelum container disentuh."
        return 1
        ;;
    esac
  done
  ns_count=$(printf %s "$rendered" | grep -c "network_mode: service:mikhmon" || true)
  if [ "$ns_count" -lt 2 ]; then
    mikhmon_compose_fail "render compose production-vpn wajib agent dan worker satu namespace app, ditemukan $ns_count. Deploy dihentikan."
    return 1
  fi
  case "$rendered" in
    *"network_mode: service:vpn-agent"*)
      mikhmon_compose_fail "render compose masih memakai namespace agent khas staging. Deploy dihentikan."
      return 1
      ;;
  esac
}

if [ "${MIKHMON_COMPOSE_PROFILE_PRINT:-0}" = "1" ]; then
  cd "$(dirname "$0")/.." || exit 1
  if mikhmon_resolve_compose; then
    echo "MIKHMON_DEPLOY_PROFILE=$MIKHMON_DEPLOY_PROFILE_RESOLVED"
    echo "MIKHMON_COMPOSE=$COMPOSE"
  else
    exit 1
  fi
fi

# Muat konfigurasi host ops (backup offsite, alert, monitor) dari berkas
# environment di luar repo, bawaan /etc/mikhmon/monitor.env mode 600.
# Hanya kunci MIKHMON_BACKUP_*, MIKHMON_ALERT_*, dan MIKHMON_MONITOR_*
# yang diambil, dan environment proses yang sudah terisi selalu menang.
# Berkas tidak dijalankan sebagai shell, jadi nilai aneh tidak dieksekusi.
mikhmon_load_host_env() {
  _host_env_file="${MIKHMON_HOST_ENV_FILE:-/etc/mikhmon/monitor.env}"
  [ -f "$_host_env_file" ] || return 0
  while IFS= read -r _line || [ -n "$_line" ]; do
    case "$_line" in
      MIKHMON_BACKUP_*=*|MIKHMON_ALERT_*=*|MIKHMON_MONITOR_*=*)
        _key="${_line%%=*}"
        _val="${_line#*=}"
        eval "_cur=\"\${$_key:-}\""
        if [ -z "$_cur" ]; then
          export "$_key=$_val"
        fi
        ;;
    esac
  done < "$_host_env_file"
  unset _host_env_file _line _key _val _cur
}
