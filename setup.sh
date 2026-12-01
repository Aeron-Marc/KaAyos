#!/bin/bash
# KaAyos Web + ML Linux/VPS Update & Bootstrap Script
# Run after a fresh `git pull` or `git clone`: bash setup.sh
set -e

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WEB_DIR="${ROOT_DIR}/kaayos"

echo "=== [1/5] Preparing .env ==="
cd "${WEB_DIR}"
if [ ! -f .env ]; then
  cp .env.example .env
  sed -i 's/^DB_DATABASE=kaayos$/DB_DATABASE=kaayos_db/' .env
  php artisan key:generate --force
fi

echo "=== [2/5] Installing PHP & Node dependencies ==="
composer install --no-dev --optimize-autoloader --no-interaction
npm ci --no-audit --no-fund
npm run build

echo "=== [3/5] Running migrations & storage link ==="
php artisan migrate --force
[ -L public/storage ] || php artisan storage:link || true

echo "=== [4/5] Refreshing Laravel caches ==="
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache

echo "=== [5/5] Restarting services (if configured) ==="
if command -v supervisorctl >/dev/null 2>&1; then
  supervisorctl restart kaayos-ml 2>/dev/null || true
  supervisorctl restart kaayos-queue 2>/dev/null || true
fi

echo "KaAyos Web update complete!"
