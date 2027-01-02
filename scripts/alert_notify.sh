#!/usr/bin/env sh
# Pengirim alert monitoring Mikhmon, nyata dan gagal tertutup.
#   ./scripts/monitor_check.sh | ./scripts/alert_notify.sh
#   ./scripts/alert_notify.sh --test
#   ./scripts/monitor_check.sh | ./scripts/alert_notify.sh --dry-run
#
# Bawaan mengirim, bukan dry-run. Alert untuk RESULT=WARN dan CRIT.
# Kanal dipilih dari konfigurasi host, urutan Telegram, email, webhook:
#   MIKHMON_ALERT_TELEGRAM_BOT_TOKEN + MIKHMON_ALERT_TELEGRAM_CHAT_ID
#   email lewat SMTP yang sudah ada, MIKHMON_SMTP_HOST, PORT, USER,
#     PASSWORD, MIKHMON_MAIL_FROM dibaca dari MIKHMON_ALERT_ENV_FILE
#     (bawaan .env aplikasi) dan tujuan MIKHMON_ALERT_EMAIL_TO atau
#     MIKHMON_ADMIN_EMAIL dari berkas yang sama. Di production ini
#     SMTP Resend mikhmon@vandiza.com yang sudah terbukti mengirim.
#   MIKHMON_ALERT_WEBHOOK_URL + MIKHMON_ALERT_TOKEN opsional.
# Konfigurasi host di /etc/mikhmon/monitor.env mode 600, token dan kata
# sandi tidak pernah di repo, tidak dicetak, dan tidak lewat argumen
# proses, melainkan berkas konfigurasi curl mode 600 sementara.
#
# WARN atau CRIT yang sama tidak dikirim ulang dalam MIKHMON_ALERT_THROTTLE_SECONDS
# (bawaan 1800) agar checker lima menit tidak membanjiri. --test selalu
# mengirim satu pesan uji bertanda jelas. Alert tanpa kanal apa pun
# keluar nonzero supaya kegagalan alert terlihat di jurnal systemd.
set -eu
cd "$(dirname "$0")/.."
. ./scripts/compose_profile.sh
mikhmon_load_host_env

MODE="execute"
case "${1:-}" in
  --dry-run) MODE="dry-run" ;;
  --test) MODE="test" ;;
  --backup-failed) MODE="backup-failed" ;;
  --run-monitor)
    # Jalan dari unit monitor: WARN dan CRIT tidak membuat unit
    # gagal bila alert terkirim atau tertahan dedupe. Keluar nonzero
    # hanya bila alert tidak terkirim, atau checker sendiri rusak
    # di luar kode WARN dan CRIT.
    monitor_code=0
    monitor_out="$(./scripts/monitor_check.sh)" || monitor_code=$?
    printf '%s\n' "$monitor_out"
    alert_code=0
    printf '%s\n' "$monitor_out" | ./scripts/alert_notify.sh || alert_code=$?
    if [ "$monitor_code" -le 2 ]; then
      exit "$alert_code"
    fi
    exit "$monitor_code"
    ;;
  --execute|"") MODE="execute" ;;
  *) echo "Pakai: alert_notify.sh [--test|--dry-run|--run-monitor|--backup-failed]" >&2; exit 2 ;;
esac

if [ "$MODE" = "backup-failed" ]; then
  LEVEL="CRIT"
  INPUT="CRIT mikhmon-backup.service gagal, periksa journalctl -u mikhmon-backup.service
RESULT=CRIT"
  printf '%s\n' "$INPUT"
elif [ "$MODE" = "test" ]; then
  INPUT="UJI ALERT Mikhmon $(date -u +%Y-%m-%dT%H:%M:%SZ)
Ini pesan uji kanal alert monitoring, bukan gangguan.
RESULT=CRIT"
else
  INPUT="$(cat)"
  printf '%s\n' "$INPUT"
  case "$INPUT" in
    *"RESULT=CRIT"*) LEVEL="CRIT" ;;
    *"RESULT=WARN"*) LEVEL="WARN" ;;
    *"RESULT=OK"*) echo "Hasil OK, alert tidak dikirim."; exit 0 ;;
    *)
      # Checker yang mati tanpa RESULT adalah gangguan sendiri,
      # bukan keadaan sehat yang boleh diam.
      LEVEL="CRIT"
      INPUT="CRIT checker monitoring tidak melaporkan RESULT
$INPUT
RESULT=CRIT"
      ;;
  esac
fi
LEVEL="${LEVEL:-CRIT}"

# Nilai SMTP dan email admin dari berkas environment aplikasi bila
# belum ada di environment proses. Hanya nama yang dikenal yang dibaca.
env_file_value() {
  _f="${MIKHMON_ALERT_ENV_FILE:-.env}"
  if [ -f "$_f" ]; then
    grep -E "^$1=" "$_f" | tail -n 1 | cut -d= -f2- || true
  fi
}
SMTP_HOST="${MIKHMON_SMTP_HOST:-$(env_file_value MIKHMON_SMTP_HOST)}"
SMTP_PORT="${MIKHMON_SMTP_PORT:-$(env_file_value MIKHMON_SMTP_PORT)}"
SMTP_PORT="${SMTP_PORT:-587}"
SMTP_USER="${MIKHMON_SMTP_USER:-$(env_file_value MIKHMON_SMTP_USER)}"
SMTP_PASSWORD="${MIKHMON_SMTP_PASSWORD:-$(env_file_value MIKHMON_SMTP_PASSWORD)}"
MAIL_FROM="${MIKHMON_MAIL_FROM:-$(env_file_value MIKHMON_MAIL_FROM)}"
MAIL_FROM="${MAIL_FROM:-mikhmon@vandiza.com}"
EMAIL_TO="${MIKHMON_ALERT_EMAIL_TO:-$(env_file_value MIKHMON_ADMIN_EMAIL)}"
TELEGRAM_TOKEN="${MIKHMON_ALERT_TELEGRAM_BOT_TOKEN:-}"
TELEGRAM_CHAT="${MIKHMON_ALERT_TELEGRAM_CHAT_ID:-}"
WEBHOOK_URL="${MIKHMON_ALERT_WEBHOOK_URL:-}"

CHANNEL=""
if [ -n "$TELEGRAM_TOKEN" ] && [ -n "$TELEGRAM_CHAT" ]; then
  CHANNEL="telegram"
elif [ -n "$SMTP_HOST" ] && [ -n "$SMTP_USER" ] && [ -n "$SMTP_PASSWORD" ] && [ -n "$EMAIL_TO" ]; then
  CHANNEL="email"
elif [ -n "$WEBHOOK_URL" ]; then
  CHANNEL="webhook"
fi

if [ "$MODE" = "dry-run" ]; then
  echo "Dry-run alert $LEVEL. Kanal terkonfigurasi: ${CHANNEL:-tidak ada}."
  exit 0
fi
if [ -z "$CHANNEL" ]; then
  echo "Alert $LEVEL TIDAK terkirim: kanal belum dikonfigurasi." >&2
  echo "Isi salah satu di /etc/mikhmon/monitor.env:" >&2
  echo "  MIKHMON_ALERT_TELEGRAM_BOT_TOKEN dan MIKHMON_ALERT_TELEGRAM_CHAT_ID, atau" >&2
  echo "  MIKHMON_ALERT_EMAIL_TO dengan SMTP aplikasi di MIKHMON_ALERT_ENV_FILE, atau" >&2
  echo "  MIKHMON_ALERT_WEBHOOK_URL." >&2
  exit 1
fi

# Tahan pengulangan CRIT yang persis sama.
STATE_DIR="${STATE_DIRECTORY:-/var/lib/mikhmon}"
if [ -n "${MIKHMON_ALERT_STATE_FILE:-}" ]; then
  STATE_FILE="$MIKHMON_ALERT_STATE_FILE"
elif [ -d "$STATE_DIR" ] && [ -w "$STATE_DIR" ]; then
  STATE_FILE="$STATE_DIR/alert-state-${MODE}"
else
  STATE_FILE="/var/lib/mikhmon/alert-state-${MODE}"
fi
THROTTLE="${MIKHMON_ALERT_THROTTLE_SECONDS:-1800}"
# Hash dedupe stabil: hanya baris WARN dan CRIT, angka volatil
# seperti persen disk, umur jam, detik antrean, dan hitungan restart
# dibuang supaya gangguan yang sama tidak terkirim ulang tiap checker
# hanya karena angkanya berubah.
NORMALIZED="$(printf '%s\n' "$INPUT" | grep -E '^(WARN|CRIT) ' | sed -E 's/[0-9]+([.,][0-9]+)?/N/g; s/[[:space:]]+/ /g' | sort -u)"
if [ -z "$NORMALIZED" ]; then
  NORMALIZED="$LEVEL"
fi
HASH="$(printf '%s\n%s\n' "$LEVEL" "$NORMALIZED" | sha256sum | cut -d' ' -f1)"
if [ "$MODE" != "test" ] && [ -f "$STATE_FILE" ]; then
  LAST_HASH="$(sed -n 's/^hash=//p' "$STATE_FILE" | tail -n 1)"
  LAST_AT="$(sed -n 's/^at=//p' "$STATE_FILE" | tail -n 1)"
  NOW="$(date +%s)"
  if [ "$LAST_HASH" = "$HASH" ] && [ -n "$LAST_AT" ] \
     && [ $((NOW - LAST_AT)) -lt "$THROTTLE" ]; then
    echo "Alert $LEVEL sama sudah dikirim $((NOW - LAST_AT)) detik lalu, ditahan sampai $THROTTLE detik."
    exit 0
  fi
fi

umask 077
WORK="$(mktemp -d)"
chmod 700 "$WORK"
trap 'rm -rf "$WORK"' EXIT INT TERM
TEXT="$(printf '%s' "$INPUT" | cut -c1-3000)"
SUBJECT="Mikhmon $LEVEL Vandiza-server-02"
[ "$MODE" = "test" ] && SUBJECT="[UJI] Alert Mikhmon Vandiza-server-02"

case "$CHANNEL" in
  telegram)
    printf 'url = "https://api.telegram.org/bot%s/sendMessage"\n' "$TELEGRAM_TOKEN" > "$WORK/curl.conf"
    chmod 600 "$WORK/curl.conf"
    curl -fsS --max-time 20 -K "$WORK/curl.conf" \
      --data-urlencode "chat_id=$TELEGRAM_CHAT" \
      --data-urlencode "text=$SUBJECT
$TEXT" >/dev/null
    ;;
  email)
    {
      echo "From: Mikhmon Vandiza <$MAIL_FROM>"
      echo "To: $EMAIL_TO"
      echo "Subject: $SUBJECT"
      echo "Date: $(date -R)"
      echo "Content-Type: text/plain; charset=utf-8"
      echo ""
      printf '%s\n' "$TEXT"
      echo ""
      echo "Checker: scripts/monitor_check.sh di Vandiza-server-02."
    } > "$WORK/message.txt"
    chmod 600 "$WORK/message.txt"
    if [ "$SMTP_PORT" = "465" ]; then
      SMTP_URL="smtps://$SMTP_HOST:$SMTP_PORT"
      TLS_OPT=""
    else
      SMTP_URL="smtp://$SMTP_HOST:$SMTP_PORT"
      TLS_OPT="--ssl-reqd"
    fi
    # Kata sandi lewat berkas konfigurasi curl mode 600, bukan argumen.
    CURL_USER_ESC="$(printf '%s:%s' "$SMTP_USER" "$SMTP_PASSWORD" | sed 's/\\/\\\\/g; s/"/\\"/g')"
    printf 'user = "%s"\n' "$CURL_USER_ESC" > "$WORK/curl.conf"
    chmod 600 "$WORK/curl.conf"
    # shellcheck disable=SC2086
    curl -fsS --max-time 30 $TLS_OPT -K "$WORK/curl.conf" \
      --url "$SMTP_URL" --mail-from "$MAIL_FROM" --mail-rcpt "$EMAIL_TO" \
      --upload-file "$WORK/message.txt" >/dev/null
    ;;
  webhook)
    JSON_TEXT="$(printf '%s' "$SUBJECT $TEXT" | tr '\r\n\t' '   ' | tr -d '\000-\037' | cut -c1-800 | sed 's/\\/\\\\/g; s/"/\\"/g')"
    if [ -n "${MIKHMON_ALERT_TOKEN:-}" ]; then
      CURL_TOK_ESC="$(printf '%s' "$MIKHMON_ALERT_TOKEN" | sed 's/\\/\\\\/g; s/"/\\"/g')"
      printf 'header = "Authorization: Bearer %s"\n' "$CURL_TOK_ESC" > "$WORK/curl.conf"
      chmod 600 "$WORK/curl.conf"
      curl -fsS --max-time 20 -K "$WORK/curl.conf" \
        -H 'Content-Type: application/json' \
        -d "{\"text\":\"$JSON_TEXT\"}" "$WEBHOOK_URL" >/dev/null
    else
      curl -fsS --max-time 20 -H 'Content-Type: application/json' \
        -d "{\"text\":\"$JSON_TEXT\"}" "$WEBHOOK_URL" >/dev/null
    fi
    ;;
esac

STATE_PARENT="$(dirname "$STATE_FILE")"
mkdir -p "$STATE_PARENT" 2>/dev/null || true
chmod 700 "$STATE_PARENT" 2>/dev/null || true
STATE_TMP="$(mktemp "${STATE_FILE}.XXXXXX" 2>/dev/null || true)"
if [ -n "$STATE_TMP" ]; then
  chmod 600 "$STATE_TMP" 2>/dev/null || true
  printf 'hash=%s\nat=%s\nchannel=%s\n' "$HASH" "$(date +%s)" "$CHANNEL" > "$STATE_TMP" 2>/dev/null \
    && mv "$STATE_TMP" "$STATE_FILE" 2>/dev/null || rm -f "$STATE_TMP" 2>/dev/null || true
fi
echo "Alert $LEVEL terkirim lewat kanal $CHANNEL."
