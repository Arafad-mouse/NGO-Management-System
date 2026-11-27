#!/bin/sh
set -e

php artisan storage:link --force 2>/dev/null || true

if [ "$SEED_DATABASE" = "true" ]; then
    php artisan migrate --seed --force
else
    php artisan migrate --force
fi

php artisan config:cache
php artisan route:cache

php-fpm -D
exec nginx -g 'daemon off;'
