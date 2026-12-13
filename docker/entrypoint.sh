#!/bin/sh
# Os caches dependem das variáveis de ambiente do container: gerados na partida, nunca no build.
set -eu

cd /var/www/html
php artisan config:cache
php artisan route:cache
php artisan event:cache

exec "$@"
