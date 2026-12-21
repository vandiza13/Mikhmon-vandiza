#!/usr/bin/env sh
set -eu
cd "$(dirname "$0")/.."
test -f .env
docker compose config --quiet
docker compose exec -T mikhmon php scripts/backup.php /var/www/html/storage/backup-before-deploy || true
docker compose build mikhmon worker
docker compose up -d mikhmon worker
for i in $(seq 1 30); do
  if curl -fsS "http://127.0.0.1:${MIKHMON_PORT:-8323}/readyz" >/dev/null; then
    echo "Deploy sehat."
    docker compose ps
    exit 0
  fi
  sleep 2
done
echo "Deploy belum sehat, periksa docker compose logs mikhmon worker." >&2
exit 1
