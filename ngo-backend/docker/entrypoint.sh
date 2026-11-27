#!/bin/sh
set -e

php artisan storage:link --force 2>/dev/null || true

php artisan migrate --force

# Seeder is not idempotent — only run it on a fresh database.
if [ "$SEED_DATABASE" = "true" ] && [ "$(php artisan tinker --execute='echo \App\Models\User::count();' 2>/dev/null)" = "0" ]; then
    php artisan db:seed --force
fi

php artisan config:cache
php artisan route:cache

php-fpm -D
exec nginx -g 'daemon off;'
