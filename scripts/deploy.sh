#!/usr/bin/env sh
set -eu
cd "$(dirname "$0")/.."
test -f .env
COMPOSE="docker compose"
if [ "${MIKHMON_VPN_ENABLED:-0}" = "1" ]; then
  COMPOSE="docker compose -f docker-compose.yml -f docker-compose.vpn.yml"
fi
$COMPOSE config --quiet
$COMPOSE exec -T mikhmon php scripts/backup.php /var/www/html/storage/backup-before-deploy || true
if [ "${MIKHMON_VPN_ENABLED:-0}" = "1" ]; then
  $COMPOSE build mikhmon worker vpn-agent
  $COMPOSE up -d vpn-agent mikhmon worker
else
  $COMPOSE build mikhmon worker
  $COMPOSE up -d mikhmon worker
fi
for i in $(seq 1 30); do
  if curl -fsS "http://127.0.0.1:${MIKHMON_PORT:-8323}/readyz" >/dev/null; then
    echo "Deploy sehat."
    $COMPOSE ps
    exit 0
  fi
  sleep 2
done
echo "Deploy belum sehat, periksa docker compose logs mikhmon worker." >&2
exit 1
