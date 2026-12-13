#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

EDGE_LISTEN="${EDGE_LISTEN:-127.0.0.1:8080}"
LARAVEL_UPSTREAM="${LARAVEL_UPSTREAM:-127.0.0.1:8000}"
UPSTREAM_HOST="${LARAVEL_UPSTREAM%:*}"
UPSTREAM_PORT="${LARAVEL_UPSTREAM##*:}"
GATEWAY_BIN="./rust/edge_gateway/target/release/edge_gateway"

PIDS=()

cleanup() {
    trap - EXIT INT TERM
    echo ""
    echo "[dev] Encerrando processos (Edge Gateway, Queue Worker e Laravel)..."
    # Ordem inversa: a borda para de aceitar tráfego antes do upstream sair.
    for ((i = ${#PIDS[@]} - 1; i >= 0; i--)); do
        kill "${PIDS[i]}" 2>/dev/null || true
    done
    wait 2>/dev/null || true
    echo "[dev] Ambiente encerrado com segurança."
}

trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

if [[ ! -x "$GATEWAY_BIN" ]]; then
    echo "[dev] $GATEWAY_BIN não encontrado: rode 'make build-rust'." >&2
    exit 1
fi

echo "[1/3] Iniciando upstream Laravel em http://${LARAVEL_UPSTREAM}..."
# Sem pipe: com pipefail, o grep -q sairia cedo e o SIGPIPE no php tornaria o teste falso.
if grep -qE '^octane:start[[:space:]]' <<< "$(php artisan list --raw)"; then
    php artisan octane:start --host="${UPSTREAM_HOST}" --port="${UPSTREAM_PORT}" --workers=2 &
else
    php artisan serve --host="${UPSTREAM_HOST}" --port="${UPSTREAM_PORT}" &
fi
PIDS+=($!)

# Aguarda o Laravel estar pronto antes de abrir o tráfego na borda Rust.
ready=false
for _ in {1..30}; do
    if curl -sf -o /dev/null "http://${LARAVEL_UPSTREAM}/up"; then
        ready=true
        break
    fi
    sleep 0.3
done
if [[ "$ready" != true ]]; then
    echo "[dev] Laravel não respondeu em http://${LARAVEL_UPSTREAM}/up." >&2
    exit 1
fi

echo "[2/3] Iniciando Queue Worker (filas financeiras e provisionamento de carteira)..."
php artisan queue:work --tries=3 --backoff=5 --sleep=1 &
PIDS+=($!)

echo "[3/3] Iniciando Rust Edge Gateway em http://${EDGE_LISTEN} -> http://${LARAVEL_UPSTREAM}..."
EDGE_LISTEN="${EDGE_LISTEN}" EDGE_UPSTREAM="${LARAVEL_UPSTREAM}" "$GATEWAY_BIN" &
PIDS+=($!)

echo ""
echo "Stack ativa! Envie requisições para: http://${EDGE_LISTEN}/api/v1/..."
echo "Pressione Ctrl+C para encerrar todos os serviços."
# Se qualquer processo cair, encerra o restante em vez de deixar a stack pela metade.
wait -n "${PIDS[@]}"
