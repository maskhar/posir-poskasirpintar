#!/bin/sh
set -eu

cd /var/www/html
mkdir -p /var/lib/carubra storage/app/public storage/app/private storage/app/runtime \
    storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs
chown -R www-data:www-data /var/lib/carubra storage bootstrap/cache

key_file=/run/secrets/carubra-pos-app-key/app.key
mkdir -p "$(dirname "$key_file")"
if [ ! -s "$key_file" ]; then
    gosu www-data php artisan key:generate --show > "$key_file.tmp"
    chmod 600 "$key_file.tmp"
    mv "$key_file.tmp" "$key_file"
fi
APP_KEY="$(cat "$key_file")"
export APP_KEY

if [ ! -f /var/lib/carubra/database.sqlite ]; then
    gosu www-data touch /var/lib/carubra/database.sqlite
fi

gosu www-data php artisan migrate --force --no-interaction
gosu www-data php artisan db:seed --class=DatabaseSeeder --force --no-interaction

exec "$@"
