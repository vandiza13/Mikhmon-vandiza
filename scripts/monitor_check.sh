#!/usr/bin/env sh
# Checker monitoring host Mikhmon, tanpa token dan tanpa mengirim alert.
# Keluaran baris STATUS=nilai, ringkasan akhir RESULT=OK|WARN|CRIT.
# Keluar 0 OK, 1 WARN, 2 CRIT. Pengiriman alert nyata terpisah di
# alert_notify.sh, kanal email SMTP Resend aplikasi atau Telegram.
#
# Ambang lewat environment: MIKHMON_MONITOR_DISK_WARN_PCT (70),
# MIKHMON_MONITOR_DISK_CRIT_PCT (85), MIKHMON_MONITOR_BACKUP_MAX_HOURS (26),
# MIKHMON_MONITOR_QUEUE_OLDEST_WARN_SECONDS (3600),
# MIKHMON_MONITOR_TLS_WARN_DAYS (14), MIKHMON_MONITOR_PUBLIC_URL opsional.
set -u
cd "$(dirname "$0")/.." || exit 2
. ./scripts/compose_profile.sh
mikhmon_load_host_env

PORT="${MIKHMON_PORT:-8323}"
if [ -z "${MIKHMON_PORT:-}" ] && [ -f .env ]; then
  PORT="$(grep -E '^MIKHMON_PORT=' .env | tail -n 1 | cut -d= -f2- || true)"
  PORT="${PORT:-8323}"
fi
RESULT=0
if [ -n "${MIKHMON_COMPOSE:-}" ]; then
  COMPOSE="$MIKHMON_COMPOSE"
else
  if ! mikhmon_resolve_compose; then
    echo "CRIT profil compose tidak valid, periksa MIKHMON_DEPLOY_PROFILE dan override production"
    echo "RESULT=CRIT"
    exit 2
  fi
fi
warn() { echo "WARN $1"; [ "$RESULT" -lt 1 ] && RESULT=1; }
crit() { echo "CRIT $1"; RESULT=2; }
ok() { echo "OK $1"; }

if curl -fsS --max-time 10 "http://127.0.0.1:${PORT}/healthz" >/dev/null 2>&1; then
  ok "healthz"
else
  crit "healthz tidak menjawab"
fi
if curl -fsS --max-time 10 "http://127.0.0.1:${PORT}/readyz" >/dev/null 2>&1; then
  ok "readyz"
else
  crit "readyz tidak menjawab"
fi

for svc in mikhmon worker; do
  id="$($COMPOSE ps --status running -q "$svc" 2>/dev/null || true)"
  if [ -n "$id" ]; then
    restarts="$(docker inspect -f '{{.RestartCount}}' "$id" 2>/dev/null || echo '?')"
    ok "container $svc berjalan restart=$restarts"
    case "$restarts" in ''|*[!0-9]*) ;; *) [ "$restarts" -ge 5 ] && warn "container $svc restart $restarts kali" ;; esac
  else
    crit "container $svc tidak berjalan"
  fi
done

if $COMPOSE exec -T worker sh -c 'test -f /var/www/html/storage/worker-heartbeat && test $(($(date +%s) - $(cat /var/www/html/storage/worker-heartbeat))) -lt 120' >/dev/null 2>&1; then
  ok "heartbeat worker segar"
else
  crit "heartbeat worker basi atau hilang"
fi

DISK_PCT="$(df -P . | awk 'NR==2 {gsub("%","",$5); print $5}')"
echo "disk_pct=$DISK_PCT"
if [ "${DISK_PCT:-0}" -ge "${MIKHMON_MONITOR_DISK_CRIT_PCT:-85}" ]; then
  crit "disk ${DISK_PCT}%"
elif [ "${DISK_PCT:-0}" -ge "${MIKHMON_MONITOR_DISK_WARN_PCT:-70}" ]; then
  warn "disk ${DISK_PCT}%"
else
  ok "disk ${DISK_PCT}%"
fi

# Umur backup lokal lengkap terbaru di dalam volume aplikasi.
BACKUP_AGE_H="$($COMPOSE exec -T mikhmon sh -c '
  newest=""
  for d in /var/www/html/storage/backups/backup-*; do
    [ -f "$d/COMPLETE" ] || continue
    t=$(stat -c %Y "$d" 2>/dev/null || echo 0)
    [ "$t" -gt "${newest:-0}" ] && newest=$t
  done
  if [ -n "$newest" ]; then echo $(( ($(date +%s) - newest) / 3600 )); fi
' 2>/dev/null || true)"
if [ -z "$BACKUP_AGE_H" ]; then
  crit "belum ada backup lokal lengkap"
else
  echo "backup_age_hours=$BACKUP_AGE_H"
  if [ "$BACKUP_AGE_H" -gt "${MIKHMON_MONITOR_BACKUP_MAX_HOURS:-26}" ]; then
    crit "backup lokal terakhir ${BACKUP_AGE_H} jam lalu"
  else
    ok "backup lokal ${BACKUP_AGE_H} jam lalu"
  fi
fi

QUEUE_JSON="$($COMPOSE exec -T mikhmon php scripts/queue_status.php 2>/dev/null || true)"
if [ -n "$QUEUE_JSON" ]; then
  echo "queue=$QUEUE_JSON"
  OLDEST="$(printf '%s' "$QUEUE_JSON" | sed -n 's/.*"email_oldest_pending_seconds":\([0-9]*\).*/\1/p')"
  if [ -n "$OLDEST" ] && [ "$OLDEST" -gt "${MIKHMON_MONITOR_QUEUE_OLDEST_WARN_SECONDS:-3600}" ]; then
    warn "antrean email tertua ${OLDEST} detik"
  fi
  case "$QUEUE_JSON" in
    *'"queue_hold":true'*) warn "antrean sedang ditahan" ;;
  esac
  EMAIL_FAILED="$(printf '%s' "$QUEUE_JSON" | sed -n 's/.*"email_failed":\([0-9]*\).*/\1/p')"
  SYNC_FAILED="$(printf '%s' "$QUEUE_JSON" | sed -n 's/.*"sync_failed":\([0-9]*\).*/\1/p')"
  [ -n "$EMAIL_FAILED" ] && [ "$EMAIL_FAILED" -gt 0 ] && warn "email gagal $EMAIL_FAILED"
  [ -n "$SYNC_FAILED" ] && [ "$SYNC_FAILED" -gt 0 ] && warn "sinkronisasi gagal $SYNC_FAILED"
else
  warn "status antrean tidak terbaca"
fi

if [ -n "${MIKHMON_MONITOR_PUBLIC_URL:-}" ] && command -v openssl >/dev/null 2>&1; then
  HOST="$(printf '%s' "$MIKHMON_MONITOR_PUBLIC_URL" | sed -E 's#^https://([^/:]+).*#\1#')"
  END="$(echo | openssl s_client -servername "$HOST" -connect "$HOST:443" 2>/dev/null | openssl x509 -noout -enddate 2>/dev/null | cut -d= -f2-)"
  if [ -n "$END" ]; then
    END_TS="$(date -d "$END" +%s 2>/dev/null || echo 0)"
    DAYS=$(( (END_TS - $(date +%s)) / 86400 ))
    echo "tls_days_left=$DAYS"
    if [ "$DAYS" -lt 7 ]; then crit "sertifikat TLS sisa $DAYS hari"
    elif [ "$DAYS" -lt "${MIKHMON_MONITOR_TLS_WARN_DAYS:-14}" ]; then warn "sertifikat TLS sisa $DAYS hari"
    else ok "sertifikat TLS sisa $DAYS hari"; fi
  else
    warn "sertifikat TLS tidak terbaca"
  fi
fi

# Agent VPN wajib hidup pada profil production-vpn, health dari dalam
# namespace app karena agent berbagi namespace itu.
if [ "${MIKHMON_DEPLOY_PROFILE_RESOLVED:-}" = "production-vpn" ] \
   || [ "${MIKHMON_DEPLOY_PROFILE_RESOLVED:-}" = "staging-vpn" ]; then
  AGENT_ID="$($COMPOSE ps --status running -q vpn-agent 2>/dev/null || true)"
  if [ -n "$AGENT_ID" ] && $COMPOSE exec -T mikhmon curl -fsS --max-time 5 http://127.0.0.1:8797/healthz >/dev/null 2>&1; then
    ok "vpn-agent sehat"
  else
    crit "vpn-agent tidak berjalan atau healthz agent gagal"
  fi
fi

# Kegagalan unit backup wajib terlihat segera, bukan menunggu umur
# backup melewati ambang. OnFailure unit mengirim alert saat gagal,
# checker ini memastikan keadaan gagal yang persisten tetap CRIT.
if command -v systemctl >/dev/null 2>&1; then
  BACKUP_UNIT_STATE="$(systemctl show -p LoadState --value mikhmon-backup.service 2>/dev/null || echo tidak-terbaca)"
  if [ "$BACKUP_UNIT_STATE" = "loaded" ]; then
    if systemctl is-failed --quiet mikhmon-backup.service 2>/dev/null; then
      crit "mikhmon-backup.service dalam keadaan gagal"
    else
      ok "mikhmon-backup.service tidak gagal"
    fi
  elif [ "$BACKUP_UNIT_STATE" = "not-found" ]; then
    case "${MIKHMON_DEPLOY_PROFILE_RESOLVED:-}" in
      production-*) crit "mikhmon-backup.service tidak terpasang" ;;
      *) ok "mikhmon-backup.service tidak terpasang di profil non production" ;;
    esac
  fi
fi

# Umur backup luar server dari penanda keberhasilan backup_offsite.sh.
OFFSITE_MARKER="${MIKHMON_BACKUP_OFFSITE_MARKER:-backups-offsite/.last-offsite-success}"
if [ -z "${MIKHMON_BACKUP_UPLOAD_DEST:-}" ]; then
  crit "tujuan backup luar server belum dikonfigurasi di /etc/mikhmon/monitor.env"
elif [ -f "$OFFSITE_MARKER" ]; then
  OFFSITE_AGE_H=$(( ($(date +%s) - $(stat -c %Y "$OFFSITE_MARKER")) / 3600 ))
  echo "offsite_backup_age_hours=$OFFSITE_AGE_H"
  if [ "$OFFSITE_AGE_H" -gt "${MIKHMON_MONITOR_OFFSITE_MAX_HOURS:-26}" ]; then
    crit "backup luar server terakhir ${OFFSITE_AGE_H} jam lalu"
  else
    ok "backup luar server ${OFFSITE_AGE_H} jam lalu"
  fi
else
  crit "belum ada backup luar server yang berhasil"
fi

# Kanal alert harus nyata, checker tanpa kanal adalah rasa aman palsu.
if [ -n "${MIKHMON_ALERT_TELEGRAM_BOT_TOKEN:-}" ] && [ -n "${MIKHMON_ALERT_TELEGRAM_CHAT_ID:-}" ]; then
  ok "kanal alert telegram terkonfigurasi"
elif grep -Eq '^MIKHMON_SMTP_HOST=.+' .env 2>/dev/null \
     && grep -Eq '^MIKHMON_SMTP_PASSWORD=.+' .env 2>/dev/null; then
  ok "kanal alert email SMTP aplikasi terkonfigurasi"
elif [ -n "${MIKHMON_ALERT_WEBHOOK_URL:-}" ]; then
  ok "kanal alert webhook terkonfigurasi"
else
  crit "kanal alert belum dikonfigurasi, CRIT tidak akan terkirim"
fi

case "$RESULT" in
  0) echo "RESULT=OK" ;;
  1) echo "RESULT=WARN" ;;
  *) echo "RESULT=CRIT" ;;
esac
exit "$RESULT"
