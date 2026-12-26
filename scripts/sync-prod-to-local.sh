#!/usr/bin/env bash
# Resynchronise l'environnement local (docker-compose.local.yml) avec la prod o2switch.
# Lecture seule côté prod : mariadb-dump --single-transaction + rsync en pull.
#   scripts/sync-prod-to-local.sh            -> BDD + images (storage/app/public)
#   scripts/sync-prod-to-local.sh --cache    -> idem + storage/app/sofascore_cache (~2,3 Go)
set -euo pipefail
cd "$(dirname "$0")/.."

PROD="sc2vagr6376@bouteille.o2switch.net"
REMOTE_APP="api.auxotracker"
COMPOSE="docker compose -f docker-compose.local.yml"
DUMP="backend/docker/dumps/prod_$(date +%Y%m%d_%H%M).sql.gz"

mkdir -p backend/docker/dumps
echo "📥 Dump BDD prod -> $DUMP"
ssh -o BatchMode=yes "$PROD" "cd ~/$REMOTE_APP && set -a && . ./.env && set +a && \
  mariadb-dump -h \"\$DB_HOST\" -u \"\$DB_USERNAME\" -p\"\$DB_PASSWORD\" --single-transaction --quick \
  --routines --triggers --no-tablespaces \"\$DB_DATABASE\" | gzip -c" > "$DUMP"

echo "🗄️  Import dans MariaDB local"
$COMPOSE up -d db
until $COMPOSE exec -T db healthcheck.sh --connect >/dev/null 2>&1; do sleep 2; done
$COMPOSE exec -T db mariadb -uroot -proot -e "DROP DATABASE IF EXISTS auxotracker; CREATE DATABASE auxotracker CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL ON auxotracker.* TO 'auxotracker'@'%';"
gunzip -c "$DUMP" | $COMPOSE exec -T db mariadb -uroot -proot auxotracker

echo "🖼️  Images (storage/app/public)"
rsync -az --delete -e "ssh -o BatchMode=yes" "$PROD:$REMOTE_APP/storage/app/public/" backend/storage/app/public/

if [[ "${1:-}" == "--cache" ]]; then
  echo "📦 Cache Sofascore"
  rsync -az --delete -e "ssh -o BatchMode=yes" "$PROD:$REMOTE_APP/storage/app/sofascore_cache/" backend/storage/app/sofascore_cache/
fi

echo "✅ Local synchronisé avec la prod"
