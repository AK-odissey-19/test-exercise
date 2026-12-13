#!/bin/sh
set -eu

# Every step is safe to repeat on each container start.
composer install --no-interaction --prefer-dist --no-progress

[ -f .env ] || cp .env.example .env
grep -q '^APP_KEY=.' .env || php artisan key:generate --force --no-interaction

php artisan migrate --force --no-interaction

exec "$@"
