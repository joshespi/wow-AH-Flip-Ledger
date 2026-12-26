#!/bin/bash
set -e

cd /var/www/html

if [ ! -f composer.json ]; then
    echo "[entrypoint] no Laravel app in src/ (composer.json missing)" >&2
    exit 1
fi

# The scheduler waits on this marker; clear it so a restart re-waits for migrations. The marker
# holds the kernel boot id (shared by every container), so after a reboot a marker left on the bind
# mount by the previous boot never matches.
rm -f storage/framework/cache/.ready

# Production gets a lean install. Anywhere else keeps dev deps so PHPUnit/Pint survive restarts.
if [ "${APP_ENV}" = "production" ]; then
    echo "[entrypoint] composer install (no dev deps)"
    composer install --no-dev --optimize-autoloader --no-interaction --quiet
else
    echo "[entrypoint] composer install (dev deps included, APP_ENV=${APP_ENV:-unset})"
    composer install --optimize-autoloader --no-interaction --quiet
fi

# npm ci only when node_modules is missing or package-lock.json changed.
if [ ! -d node_modules ] || [ package-lock.json -nt node_modules/.package-lock.json ]; then
    echo "[entrypoint] npm ci"
    npm ci --no-audit --no-fund
fi

echo "[entrypoint] npm run build"
npm run build

echo "[entrypoint] migrate"
php artisan migrate --force

# optimize caches config; prod only. It would freeze .env and could cache the real DB
# connection over phpunit's forced sqlite one.
if [ "${APP_ENV}" = "production" ]; then
    echo "[entrypoint] optimize"
    php artisan optimize
else
    php artisan optimize:clear
fi

# Production code only changes with a deploy, which restarts this container, so php-fpm need not
# check files for changes. After a hand edit or an .env change: docker compose restart app.
opcache_ini=/usr/local/etc/php/conf.d/zzz-opcache-production.ini
if [ "${APP_ENV}" = "production" ]; then
    printf 'opcache.validate_timestamps=0\nopcache.max_accelerated_files=20000\n' > "$opcache_ini"
else
    rm -f "$opcache_ini"
fi

# After every root-run artisan step: migrate can create laravel.log and optimize writes compiled
# views, and php-fpm workers (www-data) must still be able to write both.
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true

cat /proc/sys/kernel/random/boot_id > storage/framework/cache/.ready 2>/dev/null || echo unknown > storage/framework/cache/.ready

echo "[entrypoint] starting: $*"
exec "$@"
