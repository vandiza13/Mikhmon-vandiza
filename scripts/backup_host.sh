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
#   host/monitor.env       konfigurasi backup, alert, dan monitor host
#   host/backup-ssh-key    kunci SSH khusus upload backup keluar server
#   host/gpg-public.asc    kunci publik GPG recovery
#   host/docker-compose.production.yml  override production server
#   host/deploy-state/     catatan image deploy dan rollback bila ada
#   host/systemd/          unit backup, monitor, alert, proxy, firewall
#   host/etc/              config proxy dan firewall host yang ada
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
  # Inspeksi arsip dari container sebelum diekstrak oleh host root:
  # tolak symlink, hardlink, device node, jalur absolut, atau traversal "..".
  if tar -tvf "$WORK/vpn-state.tar" | awk '
    substr($1,1,1) !~ /^[-d]$/ { exit 1 }
    {
      name = $NF
      if (name ~ /^\// || name ~ /(^|\/)\.\.(\/|$)/) exit 1
    }
  '; then
    tar --no-same-owner --no-same-permissions --no-overwrite-dir \
      -xf "$WORK/vpn-state.tar" -C "$BUNDLE/vpn-state"
    chmod -R u=rwX,go= "$BUNDLE/vpn-state"
  else
    rm -f "$WORK/vpn-state.tar"
    echo "Backup ditolak: arsip vpn-state memuat entri tidak aman (symlink/device/traversal)." >&2
    exit 1
  fi
  rm -f "$WORK/vpn-state.tar"
  # State VPN wajib lengkap untuk pemulihan hub yang sama: kunci hub,
  # CA dan kunci server OpenVPN, desired state, dan material tenant.
  # Bundle tanpa salah satunya tidak bisa memulihkan tenant lama.
  for wajib in hub.key desired.json ca.crt ca.key server.crt server.key; do
    if [ ! -f "$BUNDLE/vpn-state/$wajib" ]; then
      echo "Backup ditolak: state VPN tidak memuat $wajib." >&2
      exit 1
    fi
  done
  if grep -q '"protocol": "openvpn"' "$BUNDLE/vpn-state/desired.json"; then
    if [ ! -f "$BUNDLE/vpn-state/auth.json" ]; then
      echo "Backup ditolak: state VPN OpenVPN tanpa auth.json." >&2
      exit 1
    fi
    if [ -z "$(find "$BUNDLE/vpn-state/materials" -name '*.json' -print 2>/dev/null | head -n 1)" ]; then
      echo "Backup ditolak: state VPN tanpa material tenant OpenVPN." >&2
      exit 1
    fi
  fi
  if grep -q '"kind": "router"' "$BUNDLE/vpn-state/desired.json" \
     && [ -z "$(find "$BUNDLE/vpn-state/materials" -name '*.json' -print 2>/dev/null | head -n 1)" ]; then
    echo "Backup ditolak: state VPN tanpa material tenant." >&2
    exit 1
  fi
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
# Konfigurasi ops host. Tanpa monitor.env, kunci SSH backup, dan
# kunci publik GPG, host pemulihan tidak bisa melanjutkan backup
# keluar server dan alert yang sama. Production gagal tertutup bila
# salah satunya belum terkonfigurasi atau berkasnya hilang.
IS_PRODUCTION_PROFILE=0
case "$MIKHMON_DEPLOY_PROFILE_RESOLVED" in
  production-*) IS_PRODUCTION_PROFILE=1 ;;
esac
HOST_ENV_FILE="${MIKHMON_HOST_ENV_FILE:-/etc/mikhmon/monitor.env}"
if [ -r "$HOST_ENV_FILE" ]; then
  cp "$HOST_ENV_FILE" "$BUNDLE/host/monitor.env"
  chmod 600 "$BUNDLE/host/monitor.env"
elif [ "$IS_PRODUCTION_PROFILE" = "1" ]; then
  echo "Backup ditolak: $HOST_ENV_FILE tidak terbaca, bundle pemulihan tidak lengkap." >&2
  exit 1
fi
if [ -n "${MIKHMON_BACKUP_SSH_KEY:-}" ]; then
  if [ ! -r "$MIKHMON_BACKUP_SSH_KEY" ]; then
    echo "Backup ditolak: kunci SSH backup tidak terbaca: $MIKHMON_BACKUP_SSH_KEY" >&2
    exit 1
  fi
  cp "$MIKHMON_BACKUP_SSH_KEY" "$BUNDLE/host/backup-ssh-key"
  chmod 600 "$BUNDLE/host/backup-ssh-key"
  if [ -r "$MIKHMON_BACKUP_SSH_KEY.pub" ]; then
    cp "$MIKHMON_BACKUP_SSH_KEY.pub" "$BUNDLE/host/backup-ssh-key.pub"
    chmod 600 "$BUNDLE/host/backup-ssh-key.pub"
  fi
elif [ "$IS_PRODUCTION_PROFILE" = "1" ]; then
  echo "Backup ditolak: MIKHMON_BACKUP_SSH_KEY belum dikonfigurasi, bundle pemulihan tidak lengkap." >&2
  exit 1
fi
if [ -n "${MIKHMON_BACKUP_GPG_PUBLIC_KEY_FILE:-}" ]; then
  if [ ! -r "$MIKHMON_BACKUP_GPG_PUBLIC_KEY_FILE" ]; then
    echo "Backup ditolak: kunci publik GPG tidak terbaca: $MIKHMON_BACKUP_GPG_PUBLIC_KEY_FILE" >&2
    exit 1
  fi
  cp "$MIKHMON_BACKUP_GPG_PUBLIC_KEY_FILE" "$BUNDLE/host/gpg-public.asc"
  chmod 600 "$BUNDLE/host/gpg-public.asc"
elif [ -n "${MIKHMON_BACKUP_GPG_RECIPIENT:-}" ] && command -v gpg >/dev/null 2>&1; then
  gpg --batch --armor --export "$MIKHMON_BACKUP_GPG_RECIPIENT" > "$BUNDLE/host/gpg-public.asc" || true
  if [ ! -s "$BUNDLE/host/gpg-public.asc" ]; then
    rm -f "$BUNDLE/host/gpg-public.asc"
    if [ "$IS_PRODUCTION_PROFILE" = "1" ]; then
      echo "Backup ditolak: kunci publik GPG recipient tidak bisa diekspor, bundle tidak lengkap." >&2
      exit 1
    fi
  else
    chmod 600 "$BUNDLE/host/gpg-public.asc"
  fi
elif [ "$IS_PRODUCTION_PROFILE" = "1" ]; then
  echo "Backup ditolak: kunci publik GPG belum dikonfigurasi, bundle pemulihan tidak lengkap." >&2
  exit 1
fi

# Unit systemd backup, monitor, dan alert wajib ikut, plus unit
# proxy dan firewall production yang ada di host.
for unit in mikhmon-backup.service mikhmon-backup.timer \
            mikhmon-monitor.service mikhmon-monitor.timer \
            mikhmon-backup-alert.service \
            mikhmon-production-proxy.service mikhmon-production-firewall.service; do
  if [ -r "/etc/systemd/system/$unit" ]; then
    mkdir -p "$BUNDLE/host/systemd"
    cp "/etc/systemd/system/$unit" "$BUNDLE/host/systemd/$unit"
    chmod 600 "$BUNDLE/host/systemd/$unit"
  elif [ "$IS_PRODUCTION_PROFILE" = "1" ]; then
    case "$unit" in
      mikhmon-backup.service|mikhmon-backup.timer|mikhmon-monitor.service|mikhmon-monitor.timer)
        echo "Backup ditolak: unit $unit tidak terbaca di /etc/systemd/system, bundle pemulihan tidak lengkap." >&2
        exit 1
        ;;
    esac
  fi
done
# Config proxy dan firewall host yang ada, hanya path dikenal.
for host_config in /etc/caddy/Caddyfile /etc/nginx/nginx.conf \
                   /etc/ufw/user.rules /etc/ufw/user6.rules \
                   /etc/nftables.conf /etc/iptables/rules.v4 /etc/iptables/rules.v6; do
  if [ -r "$host_config" ] && [ -f "$host_config" ]; then
    mkdir -p "$BUNDLE/host$(dirname "$host_config")"
    cp "$host_config" "$BUNDLE/host$host_config"
    chmod 600 "$BUNDLE/host$host_config"
  fi
done
for host_config_dir in /etc/caddy/conf.d /etc/nginx/sites-enabled; do
  if [ -d "$host_config_dir" ]; then
    for host_config in "$host_config_dir"/*; do
      [ -f "$host_config" ] && [ -r "$host_config" ] || continue
      mkdir -p "$BUNDLE/host$host_config_dir"
      cp "$host_config" "$BUNDLE/host$host_config"
      chmod 600 "$BUNDLE/host$host_config"
    done
  fi
done

# Manifest mencatat image yang benar benar berjalan saat bundle
# dibuat, dibaca dari container, bukan tag di .env yang bisa basi.
running_image() {
  _svc_id="$($COMPOSE ps --status running -q "$1" 2>/dev/null || true)"
  if [ -n "$_svc_id" ]; then
    docker inspect -f '{{.Config.Image}} {{.Image}}' "$_svc_id" 2>/dev/null || echo "tidak terbaca"
  else
    echo "tidak berjalan"
  fi
}
APP_IMAGE="$(running_image mikhmon)"
WORKER_IMAGE="$(running_image worker)"
AGENT_IMAGE="tidak ada"
case "$MIKHMON_DEPLOY_PROFILE_RESOLVED" in
  *-vpn) AGENT_IMAGE="$(running_image vpn-agent)" ;;
esac
APP_CONTAINER_ID="$($COMPOSE ps --status running -q mikhmon 2>/dev/null || true)"
RUNNING_COMMIT="tidak tercatat"
if [ -n "$APP_CONTAINER_ID" ]; then
  RUNNING_COMMIT="$(docker inspect -f '{{range .Config.Env}}{{println .}}{{end}}' "$APP_CONTAINER_ID" 2>/dev/null | sed -n 's/^MIKHMON_GIT_COMMIT=//p' | tail -n 1)"
  RUNNING_COMMIT="${RUNNING_COMMIT:-tidak tercatat}"
fi
{
  echo "bundle=$BUNDLE_NAME"
  echo "bundle_schema=2"
  echo "created_at=$STAMP"
  echo "label=$LABEL"
  echo "profile=$MIKHMON_DEPLOY_PROFILE_RESOLVED"
  echo "git_commit=$RUNNING_COMMIT"
  echo "image_app=$APP_IMAGE"
  echo "image_worker=$WORKER_IMAGE"
  echo "image_agent=$AGENT_IMAGE"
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
