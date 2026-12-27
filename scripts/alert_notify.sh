#!/usr/bin/env sh
# Template pengirim alert monitoring. Bawaan dry-run, tidak mengirim apa pun.
#   ./scripts/monitor_check.sh | ./scripts/alert_notify.sh
#   ./scripts/monitor_check.sh | ./scripts/alert_notify.sh --execute
#
# Kanal alert belum dipilih Bagus. Konfigurasi hanya lewat environment host:
#   MIKHMON_ALERT_WEBHOOK_URL  alamat webhook kanal terpilih, kosong berarti mati.
#   MIKHMON_ALERT_TOKEN        token kanal bila perlu, jangan pernah di repo.
# Payload JSON generik {"text": "..."} yang diterima banyak webhook.
# Alert hanya dikirim untuk RESULT=CRIT, WARN cukup ringkasan berkala.
set -eu

EXECUTE=0
[ "${1:-}" = "--execute" ] && EXECUTE=1
INPUT="$(cat)"
printf '%s\n' "$INPUT"
case "$INPUT" in
  *"RESULT=CRIT"*) ;;
  *) echo "Tidak ada CRIT, alert tidak dikirim."; exit 0 ;;
esac

URL="${MIKHMON_ALERT_WEBHOOK_URL:-}"
if [ "$EXECUTE" != "1" ]; then
  echo "Dry-run alert CRIT. Tetapkan MIKHMON_ALERT_WEBHOOK_URL dan pakai --execute sesudah kanal dipilih Bagus."
  exit 0
fi
if [ -z "$URL" ]; then
  echo "Alert tidak terkirim: MIKHMON_ALERT_WEBHOOK_URL kosong, kanal belum dipilih." >&2
  exit 1
fi
TEXT="$(printf '%s' "$INPUT" | tr '\n' ' ' | cut -c1-900)"
# Escape JSON minimal untuk teks hasil checker kita sendiri.
TEXT="$(printf '%s' "$TEXT" | sed 's/\\/\\\\/g; s/"/\\"/g')"
if [ -n "${MIKHMON_ALERT_TOKEN:-}" ]; then
  curl -fsS --max-time 15 -H 'Content-Type: application/json' \
    -H "Authorization: Bearer $MIKHMON_ALERT_TOKEN" \
    -d "{\"text\":\"Mikhmon CRIT: $TEXT\"}" "$URL" >/dev/null
else
  curl -fsS --max-time 15 -H 'Content-Type: application/json' \
    -d "{\"text\":\"Mikhmon CRIT: $TEXT\"}" "$URL" >/dev/null
fi
echo "Alert CRIT terkirim ke kanal terkonfigurasi."
