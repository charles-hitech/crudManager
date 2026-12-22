#!/bin/sh
set -e
cd /var/www/html

[ -f .env ] || cp .env.example .env

if [ -n "$DB_HOST" ] && [ "$DB_CONNECTION" = "mysql" ]; then
  echo "Waiting for database at $DB_HOST:${DB_PORT:-3306}..."
  until php -r 'try { new PDO("mysql:host=".getenv("DB_HOST").";port=".(getenv("DB_PORT")?:3306), getenv("DB_USERNAME"), getenv("DB_PASSWORD")); } catch (Throwable $e) { exit(1); }'; do
    sleep 2
  done
fi

# Share one generated key across all containers via the storage volume (unless APP_KEY is provided).
if [ -z "$APP_KEY" ]; then
  grep -q "^base64:" storage/.app_key 2>/dev/null || echo "base64:$(head -c 32 /dev/urandom | base64)" > storage/.app_key
  export APP_KEY="$(cat storage/.app_key)"
fi

# php artisan serve does not forward environment variables to its child server: keep the key in .env as well.
if [ -n "$APP_KEY" ] && ! grep -q "^APP_KEY=base64:" .env; then
  sed -i "s|^APP_KEY=.*|APP_KEY=$APP_KEY|" .env
fi

php artisan package:discover --ansi >/dev/null 2>&1 || true
[ -e public/storage ] || php artisan storage:link >/dev/null 2>&1 || true

if [ "$RUN_MIGRATIONS" = "true" ]; then
  php artisan migrate --force
fi

if [ "$RUN_SEED" = "true" ] && [ ! -e storage/.seeded ]; then
  php artisan db:seed --force
  touch storage/.seeded
fi

exec "$@"
