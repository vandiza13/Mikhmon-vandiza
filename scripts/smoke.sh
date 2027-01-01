#!/usr/bin/env sh
# Smoke test sesudah deploy atau rollback, tanpa login dan tanpa secret.
# Memeriksa healthz, readyz, halaman utama, versi bila diharapkan, dan
# heartbeat worker. Keluar nonzero bila ada yang gagal.
set -eu
cd "$(dirname "$0")/.."
PORT="${MIKHMON_PORT:-8323}"
BASE="http://127.0.0.1:${PORT}"
if [ -n "${MIKHMON_COMPOSE:-}" ]; then
  COMPOSE="$MIKHMON_COMPOSE"
else
  . ./scripts/compose_profile.sh
  mikhmon_resolve_compose
fi

ok=0
i=1
while [ "$i" -le 30 ]; do
  if curl -fsS "$BASE/healthz" >/tmp/mikhmon-healthz.json 2>/dev/null \
     && curl -fsS "$BASE/readyz" >/dev/null 2>/dev/null; then
    ok=1
    break
  fi
  sleep 2
  i=$((i + 1))
done
if [ "$ok" != "1" ]; then
  echo "Smoke gagal: healthz atau readyz tidak sehat di $BASE" >&2
  exit 1
fi
echo "Smoke healthz dan readyz lulus: $(cat /tmp/mikhmon-healthz.json)"

if [ -n "${MIKHMON_EXPECTED_VERSION:-}" ]; then
  if ! grep -q "\"version\":\"${MIKHMON_EXPECTED_VERSION}\"" /tmp/mikhmon-healthz.json; then
    echo "Smoke gagal: versi berjalan bukan ${MIKHMON_EXPECTED_VERSION}" >&2
    exit 1
  fi
  echo "Smoke versi ${MIKHMON_EXPECTED_VERSION} lulus."
fi

code="$(curl -s -o /dev/null -w '%{http_code}' "$BASE/")"
if [ "$code" != "200" ]; then
  echo "Smoke gagal: halaman utama menjawab HTTP $code" >&2
  exit 1
fi
echo "Smoke halaman utama HTTP 200 lulus."

if [ "${MIKHMON_SMOKE_SKIP_WORKER:-0}" != "1" ]; then
  if ! $COMPOSE exec -T worker sh -c 'test -f /var/www/html/storage/worker-heartbeat && test $(($(date +%s) - $(cat /var/www/html/storage/worker-heartbeat))) -lt 120'; then
    echo "Smoke gagal: heartbeat worker tidak segar." >&2
    exit 1
  fi
  echo "Smoke heartbeat worker lulus."
  $COMPOSE exec -T mikhmon php scripts/queue_status.php || true
fi
if [ "${MIKHMON_DEPLOY_PROFILE_RESOLVED:-}" = "production-vpn" ] \
   || [ "${MIKHMON_DEPLOY_PROFILE_RESOLVED:-}" = "staging-vpn" ]; then
  if ! $COMPOSE exec -T mikhmon curl -fsS --max-time 5 http://127.0.0.1:8797/healthz >/dev/null; then
    echo "Smoke gagal: healthz vpn-agent tidak menjawab." >&2
    exit 1
  fi
  echo "Smoke vpn-agent lulus."
fi
echo "Smoke test lulus semua."
