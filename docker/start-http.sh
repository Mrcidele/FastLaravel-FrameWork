#!/bin/sh
# Upstream HTTP do Laravel em 127.0.0.1:8000 (atrás do rust/edge_gateway), na melhor opção disponível:
#   1. Octane + FrankenPHP (worker mode)  — exige laravel/octane no composer.json e o binário frankenphp
#   2. FrankenPHP clássico (php-server)    — imagem dunglas/frankenphp, sem Octane
#   3. php artisan serve                   — último recurso (servidor embutido do PHP)
# `exec` mantém o PID do processo final, para o supervisord entregar os sinais de parada.
set -eu

cd "$(dirname "$0")/.."
HOST="${HTTP_UPSTREAM_HOST:-127.0.0.1}"
PORT="${HTTP_UPSTREAM_PORT:-8000}"

has_frankenphp() { command -v frankenphp >/dev/null 2>&1; }

if has_frankenphp && php artisan list --raw | grep -qE '^octane:start[[:space:]]'; then
    echo "[http] Octane (FrankenPHP) em ${HOST}:${PORT}"
    exec php artisan octane:start --server=frankenphp --host="$HOST" --port="$PORT" --workers=4 --max-requests=1000
fi

if has_frankenphp; then
    echo "[http] FrankenPHP php-server em ${HOST}:${PORT} (laravel/octane não instalado)"
    exec frankenphp php-server --listen "${HOST}:${PORT}" --root public/
fi

echo "[http] php artisan serve em ${HOST}:${PORT} (sem FrankenPHP nem Octane)"
export PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-4}"
exec php artisan serve --host="$HOST" --port="$PORT" --no-reload
