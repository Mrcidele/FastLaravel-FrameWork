#!/usr/bin/env bash
# Smoke test de carga e caos sem k6: curl paralelo (xargs -P) + openssl, contra a stack já no ar
# (edge_gateway em GATEWAY_URL → Laravel em LARAVEL_URL; ex.: `make dev`). Fases:
#   1. contas via `dev:load-fixtures` (saldo entra por depósito, no ledger)
#   2. rajada de GET /api/v1/wallet
#   3. transferências concorrentes assinadas (id, e-mail, telefone) + mesma Idempotency-Key em paralelo
#   4. borda: Idempotency-Key inválida → 422 e flood → 429, p95 < 50ms (gateway próprio, sem tocar o PHP)
#   5. caos: Closed → Open (503 + Retry-After) → Half-Open (uma sonda) → Closed (gateway + upstream de caos)
#   6. k6 (tests/load/*.js), se o binário existir
#   7. integridade: soma dos saldos conservada e `finance:reconcile-wallets --sync` sem divergência
# Sai com 1 se qualquer verificação falhar. Usa o mesmo .env/variáveis da stack (banco, segredos).
set -euo pipefail

cd "$(dirname "$0")/.."

GATEWAY_URL="${GATEWAY_URL:-http://127.0.0.1:8080}"
LARAVEL_URL="${LARAVEL_URL:-http://127.0.0.1:8000}"
USERS="${LOAD_USERS:-8}"
BALANCE="${LOAD_BALANCE:-50000}"
READS_PER_USER="${LOAD_READS_PER_USER:-10}"
TRANSFERS_PER_USER="${LOAD_TRANSFERS_PER_USER:-12}"
CONCURRENCY="${LOAD_CONCURRENCY:-16}"
EDGE_PORT="${LOAD_EDGE_PORT:-18081}"
CHAOS_GATEWAY_PORT="${LOAD_CHAOS_GATEWAY_PORT:-18082}"
CHAOS_UPSTREAM_PORT="${LOAD_CHAOS_UPSTREAM_PORT:-18090}"
CHAOS_OPEN_MS=2000
CHAOS_THRESHOLD=3
GATEWAY_BIN="./rust/edge_gateway/target/release/edge_gateway"
TRANSFERS_PATH="/api/v1/transfers"

WORK="$(mktemp -d)"
PIDS=()
FAILURES=0

cleanup() {
    for pid in "${PIDS[@]}"; do
        kill "$pid" 2>/dev/null || true
    done
    wait 2>/dev/null || true
    rm -rf "${WORK:?}"
}
trap cleanup EXIT

log() { printf '\n\033[1m== %s\033[0m\n' "$*"; }
ok() { printf '  \033[32mOK\033[0m   %s\n' "$*"; }
ko() { printf '  \033[31mFALHA\033[0m %s\n' "$*"; FAILURES=$((FAILURES + 1)); }
expect() { if [[ "$1" == "$2" ]]; then ok "$3 ($1)"; else ko "$3: esperado $2, obtido $1"; fi; }

# Lê config() do Laravel sem imprimir o valor no terminal.
laravel_config() {
    php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php";
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo (string) config($argv[1]);' -- "$1"
}

wait_http() {
    for _ in $(seq 1 50); do
        curl -s -o /dev/null --max-time 1 "$1" && return 0
        sleep 0.1
    done
    echo "Sem resposta em $1" >&2
    return 1
}

port_free() {
    if curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$1/"; then
        echo "Porta $1 já está em uso (ajuste LOAD_*_PORT)." >&2
        exit 1
    fi
}

# Percentil 95 (ms) de uma coluna de tempos em segundos.
p95_ms() {
    sort -n | awk '{ v[NR] = $1 } END { if (NR == 0) { print 0; exit } i = int(NR * 0.95 + 0.999999); if (i < 1) i = 1; printf "%.1f", v[i] * 1000 }'
}

count_status() { awk -v s="$2" '$1 == s { n++ } END { print n + 0 }' "$1"; }

# ---------------------------------------------------------------------------------------------------
# Funções executadas em paralelo pelo xargs (bash -c): recebem tudo por argumento e variáveis exportadas.

sign() { # timestamp método path corpo
    printf '%s' "$1.$2.$3.$4" | openssl dgst -sha256 -hmac "$API_SIGNING_SECRET" | awk '{ print $NF }'
}

traceparent() { echo "00-$(openssl rand -hex 16)-$(openssl rand -hex 8)-01"; }

# Saída: status tempo_total arquivo_do_corpo
signed_post() { # url path token corpo idempotency_key saída
    local ts sig
    ts="$(date +%s)"
    sig="$(sign "$ts" POST "$2" "$4")"
    curl -s -o "$6" -w "%{http_code} %{time_total} $6\n" -X POST "$1$2" \
        -H "Authorization: Bearer $3" -H 'Content-Type: application/json' -H 'Accept: application/json' \
        -H "Idempotency-Key: $5" -H "X-Timestamp: $ts" -H "X-Signature: $sig" \
        -H "traceparent: $(traceparent)" --data-binary "$4"
}

read_wallet() { # token saída
    curl -s -o "$2" -w "%{http_code} %{time_total} $2\n" "$GATEWAY_URL/api/v1/wallet" \
        -H "Authorization: Bearer $1" -H 'Accept: application/json' -H "traceparent: $(traceparent)"
}

transfer_job() { # n token corpo [idempotency_key]
    signed_post "$GATEWAY_URL" "$TRANSFERS_PATH" "$2" "$3" "${4:-$(cat /proc/sys/kernel/random/uuid)}" "$WORK/transfer-$1.json"
}

edge_job() { # n token
    curl -s -D "$WORK/edge-$1.h" -o "$WORK/edge-$1.json" -w "%{http_code} %{time_total} $WORK/edge-$1.json\n" \
        -X POST "http://127.0.0.1:$EDGE_PORT$TRANSFERS_PATH" -H "Authorization: Bearer $2" \
        -H 'Content-Type: application/json' -H 'Accept: application/json' -H 'Idempotency-Key: not-a-uuid' \
        -H "traceparent: $(traceparent)" --data-binary '{}'
}

chaos_get() { # n
    curl -s -D "$WORK/chaos-$1.h" -o /dev/null -w "%{http_code}\n" "http://127.0.0.1:$CHAOS_GATEWAY_PORT/api/v1/chaos-probe"
}

export GATEWAY_URL TRANSFERS_PATH WORK EDGE_PORT CHAOS_GATEWAY_PORT API_SIGNING_SECRET
export -f sign traceparent signed_post read_wallet transfer_job edge_job chaos_get

# ---------------------------------------------------------------------------------------------------
log "0. Pré-requisitos"
[[ -x "$GATEWAY_BIN" ]] || { echo "$GATEWAY_BIN não encontrado: rode 'make build-rust'." >&2; exit 1; }
curl -sf -o /dev/null --max-time 3 "$LARAVEL_URL/up" || { echo "Laravel fora do ar em $LARAVEL_URL (rode 'make dev')." >&2; exit 1; }
curl -sf -o /dev/null --max-time 3 "$GATEWAY_URL/up" || { echo "edge_gateway fora do ar em $GATEWAY_URL (rode 'make dev')." >&2; exit 1; }
API_SIGNING_SECRET="$(laravel_config finance.api_signing_secret)"
[[ -n "$API_SIGNING_SECRET" ]] || { echo "API_SIGNING_SECRET vazio na configuração do Laravel." >&2; exit 1; }
export API_SIGNING_SECRET
for port in "$EDGE_PORT" "$CHAOS_GATEWAY_PORT" "$CHAOS_UPSTREAM_PORT"; do port_free "$port"; done
ok "stack no ar: $GATEWAY_URL → $LARAVEL_URL (banco: $(laravel_config database.default))"

# ---------------------------------------------------------------------------------------------------
log "1. Contas de carga ($USERS × $BALANCE centavos)"
ACCOUNTS="$WORK/accounts.json"
php artisan dev:load-fixtures --users="$USERS" --balance="$BALANCE" --output="$ACCOUNTS" --ttl=30 --no-ansi
mapfile -t IDS < <(jq -r '.[].user_id' "$ACCOUNTS")
mapfile -t TOKENS < <(jq -r '.[].token' "$ACCOUNTS")
mapfile -t EMAILS < <(jq -r '.[].email' "$ACCOUNTS")
mapfile -t PHONES < <(jq -r '.[].phone' "$ACCOUNTS")
INITIAL_TOTAL=$((USERS * BALANCE))

# ---------------------------------------------------------------------------------------------------
log "2. Rajada de leituras: $((USERS * READS_PER_USER)) × GET /api/v1/wallet (concorrência $CONCURRENCY)"
: > "$WORK/reads.plan"
for ((r = 0; r < READS_PER_USER; r++)); do
    for ((u = 0; u < USERS; u++)); do echo "${TOKENS[u]} $WORK/read-$u-$r.json" >> "$WORK/reads.plan"; done
done
xargs -P "$CONCURRENCY" -L 1 bash -c 'read_wallet "$@"' _ < "$WORK/reads.plan" > "$WORK/reads.out"
READS_TOTAL=$(wc -l < "$WORK/reads.out")
READS_OK=$(count_status "$WORK/reads.out" 200)
READS_429=$(count_status "$WORK/reads.out" 429)
expect "$((READS_OK + READS_429))" "$READS_TOTAL" "leituras 200 (ou 429 do rate limit)"
echo "     200=$READS_OK 429=$READS_429 p95=$(awk '{ print $2 }' "$WORK/reads.out" | p95_ms)ms"

# ---------------------------------------------------------------------------------------------------
log "3. Transferências concorrentes: $((USERS * TRANSFERS_PER_USER)) assinadas (id, e-mail, telefone)"
: > "$WORK/transfers.plan"
n=0
for ((t = 0; t < TRANSFERS_PER_USER; t++)); do
    for ((u = 0; u < USERS; u++)); do
        to=$(((u + 1 + RANDOM % (USERS - 1)) % USERS))
        amount=$((1 + RANDOM % (BALANCE / 4)))
        case $((n % 3)) in
            0) recipient="\"to_user_id\":${IDS[to]}" ;;
            1) recipient="\"to_key\":\"  ${EMAILS[to]^^} \"" ;;
            2) p="${PHONES[to]}"; recipient="\"to_key\":\"(${p:0:2}) ${p:2:5}-${p:7}\"" ;;
        esac
        printf '%s %s %s\n' "$n" "${TOKENS[u]}" "{\"amount_cents\":$amount,\"description\":\"load smoke\",$recipient}" >> "$WORK/transfers.plan"
        n=$((n + 1))
    done
done
# Os corpos JSON têm espaços: cada linha vai inteira para o job (n token corpo).
xargs -P "$CONCURRENCY" -d '\n' -I {} bash -c 'set -f; line="$1"; n="${line%% *}"; rest="${line#* }"; token="${rest%% *}"; body="${rest#* }"; transfer_job "$n" "$token" "$body"' _ {} \
    < "$WORK/transfers.plan" > "$WORK/transfers.out"
T_TOTAL=$(wc -l < "$WORK/transfers.out")
T_201=$(count_status "$WORK/transfers.out" 201)
T_422=$(count_status "$WORK/transfers.out" 422)
T_429=$(count_status "$WORK/transfers.out" 429)
T_422_FUNDS=$(awk '$1 == 422 { print $3 }' "$WORK/transfers.out" | xargs -r grep -l -e 'Saldo insuficiente' -e 'Valor acima do limite' | wc -l)
expect "$((T_201 + T_422 + T_429))" "$T_TOTAL" "transferências 201, 422 ou 429"
expect "$T_422_FUNDS" "$T_422" "todo 422 é saldo ou limite (chaves resolvidas)"
[[ "$T_201" -gt 0 ]] && ok "transferências concluídas: $T_201" || ko "nenhuma transferência concluída"
echo "     201=$T_201 422=$T_422 429=$T_429 p95=$(awk '{ print $2 }' "$WORK/transfers.out" | p95_ms)ms"

sleep 2 # recompõe o token bucket da borda antes da rajada com a mesma chave
DUP_KEY="$(cat /proc/sys/kernel/random/uuid)"
DUP_BODY="{\"to_user_id\":${IDS[1]},\"amount_cents\":1,\"description\":\"load smoke dup\"}"
seq 1 10 | xargs -P 10 -I {} bash -c 'transfer_job "dup-$1" "$2" "$3" "$4"' _ {} "${TOKENS[0]}" "$DUP_BODY" "$DUP_KEY" > "$WORK/dup.out"
D_201=$(count_status "$WORK/dup.out" 201)
D_OTHER=$(awk '$1 != 200 && $1 != 201 && $1 != 409 { n++ } END { print n + 0 }' "$WORK/dup.out")
D_REFS=$(awk '$1 == 200 || $1 == 201 { print $3 }' "$WORK/dup.out" | xargs -r jq -r '.data.reference_id' | sort -u | wc -l)
expect "$D_201" 1 "mesma Idempotency-Key ×10 em paralelo: um único 201"
expect "$D_OTHER" 0 "demais respostas 200 (replay) ou 409 (em voo)"
expect "$D_REFS" 1 "um único reference_id"

# ---------------------------------------------------------------------------------------------------
log "4. Bloqueio na borda (gateway :$EDGE_PORT, burst 30, 5/s): 422 de chave inválida e 429"
EDGE_LISTEN="127.0.0.1:$EDGE_PORT" EDGE_UPSTREAM="${LARAVEL_URL#http://}" EDGE_RATE_BURST=30 EDGE_RATE_PER_SEC=5 \
    "$GATEWAY_BIN" > "$WORK/edge-gateway.log" 2>&1 &
PIDS+=($!)
wait_http "http://127.0.0.1:$EDGE_PORT/up"
seq 1 25 | xargs -P 8 -I {} bash -c 'edge_job "$1" "$2"' _ {} "${TOKENS[0]}" > "$WORK/edge-422.out"
seq 26 125 | xargs -P 8 -I {} bash -c 'edge_job "$1" "$2"' _ {} "${TOKENS[0]}" > "$WORK/edge-flood.out"
E_422_EDGE=$(awk '{ print $3 }' "$WORK/edge-422.out" | xargs -r grep -l 'UUID v4 ou v7' | wc -l)
E_429=$(count_status "$WORK/edge-flood.out" 429)
E_OTHER=$(cat "$WORK/edge-422.out" "$WORK/edge-flood.out" | awk '$1 != 422 && $1 != 429 { n++ } END { print n + 0 }')
E_RETRY=$(grep -lis '^retry-after:' "$WORK"/edge-*.h | wc -l)
E_P95=$(cat "$WORK/edge-422.out" "$WORK/edge-flood.out" | awk '{ print $2 }' | p95_ms)
expect "$E_422_EDGE" 25 "Idempotency-Key inválida → 422 da borda"
expect "$E_OTHER" 0 "flood só recebe 422/429"
[[ "$E_429" -gt 0 ]] && ok "rate limit acionado: $E_429 × 429" || ko "flood não gerou 429"
expect "$E_RETRY" "$E_429" "todo 429 com Retry-After"
awk -v p="$E_P95" 'BEGIN { exit !(p < 50) }' && ok "p95 da borda ${E_P95}ms < 50ms" || ko "p95 da borda ${E_P95}ms >= 50ms"

# ---------------------------------------------------------------------------------------------------
log "5. Caos no circuit breaker (gateway :$CHAOS_GATEWAY_PORT → upstream de caos :$CHAOS_UPSTREAM_PORT)"
mkdir -p "$WORK/chaos"
CHAOS_STATE_DIR="$WORK/chaos" php -S "127.0.0.1:$CHAOS_UPSTREAM_PORT" tests/load/chaos-upstream.php > "$WORK/chaos-upstream.log" 2>&1 &
PIDS+=($!)
EDGE_LISTEN="127.0.0.1:$CHAOS_GATEWAY_PORT" EDGE_UPSTREAM="127.0.0.1:$CHAOS_UPSTREAM_PORT" EDGE_RATE_BURST=1000 \
    EDGE_CB_FAILURE_THRESHOLD="$CHAOS_THRESHOLD" EDGE_CB_MIN_REQUESTS=100 EDGE_CB_OPEN_MS="$CHAOS_OPEN_MS" \
    "$GATEWAY_BIN" > "$WORK/chaos-gateway.log" 2>&1 &
PIDS+=($!)
CONTROL="http://127.0.0.1:$CHAOS_UPSTREAM_PORT/__chaos/mode"
wait_http "$CONTROL"
wait_http "http://127.0.0.1:$CHAOS_GATEWAY_PORT/up"
mode() { curl -s -o /dev/null -X POST --data-binary "$1" "$CONTROL"; }
hits() { curl -s "$CONTROL" | jq -r '.hits'; }

mode up
expect "$(chaos_get c1)" 200 "Closed: requisição chega ao upstream"
mode down
for i in $(seq 1 "$CHAOS_THRESHOLD"); do expect "$(chaos_get "f$i")" 500 "Closed: falha $i/$CHAOS_THRESHOLD repassada"; done
expect "$(chaos_get open)" 503 "Open: 503 imediato"
grep -qi '^retry-after: [1-9]' "$WORK/chaos-open.h" && ok "Open: Retry-After presente" || ko "Open sem Retry-After"
expect "$(hits)" "$CHAOS_THRESHOLD" "Open: upstream não recebeu a requisição barrada"
mode slow
sleep "$(awk -v ms="$CHAOS_OPEN_MS" 'BEGIN { print ms / 1000 + 0.3 }')"
seq 1 5 | xargs -P 5 -I {} bash -c 'chaos_get "h$1"' _ {} > "$WORK/half-open.out"
expect "$(count_status "$WORK/half-open.out" 200)" 1 "Half-Open: uma única sonda passa"
expect "$(count_status "$WORK/half-open.out" 503)" 4 "Half-Open: as concorrentes recebem 503"
expect "$(hits)" 1 "Half-Open: upstream recebeu só a sonda"
mode up
for i in 1 2 3; do expect "$(chaos_get "r$i")" 200 "Closed de novo: requisição $i"; done

# ---------------------------------------------------------------------------------------------------
log "6. k6"
if command -v k6 > /dev/null; then
    k6 run --quiet -e ACCOUNTS_FILE="$ACCOUNTS" -e API_SIGNING_SECRET="$API_SIGNING_SECRET" -e BASE_URL="$GATEWAY_URL" \
        -e EDGE_URL="http://127.0.0.1:$EDGE_PORT" -e DURATION="${K6_DURATION:-15s}" tests/load/k6_financial_stress.js \
        && ok "k6_financial_stress.js" || ko "k6_financial_stress.js"
    k6 run --quiet -e GATEWAY_URL="http://127.0.0.1:$CHAOS_GATEWAY_PORT" -e CONTROL_URL="http://127.0.0.1:$CHAOS_UPSTREAM_PORT" \
        -e FAILURE_THRESHOLD="$CHAOS_THRESHOLD" -e OPEN_MS="$CHAOS_OPEN_MS" tests/load/k6_chaos_breaker.js \
        && ok "k6_chaos_breaker.js" || ko "k6_chaos_breaker.js"
else
    echo "  k6 não instalado: cenários k6 pulados (o smoke acima cobre as mesmas verificações)."
fi

# ---------------------------------------------------------------------------------------------------
log "7. Integridade"
FINAL_TOTAL=0
for ((u = 0; u < USERS; u++)); do
    status=""
    for _ in 1 2 3 4 5 6; do
        status=$(read_wallet "${TOKENS[u]}" "$WORK/final-$u.json" | awk '{ print $1 }')
        [[ "$status" == 429 ]] || break
        sleep 10 # throttle do Laravel por minuto
    done
    [[ "$status" == 200 ]] || { ko "GET /api/v1/wallet do usuário ${IDS[u]} respondeu $status"; continue; }
    balance=$(jq -r '.data.balance_cents' "$WORK/final-$u.json")
    [[ "$balance" -ge 0 ]] || ko "saldo negativo no usuário ${IDS[u]}: $balance"
    FINAL_TOTAL=$((FINAL_TOTAL + balance))
done
expect "$FINAL_TOTAL" "$INITIAL_TOTAL" "soma dos saldos das contas de carga conservada"

if php artisan finance:reconcile-wallets --sync --no-ansi > "$WORK/reconcile.out" 2>&1 && grep -q 'Nenhuma divergência' "$WORK/reconcile.out"; then
    ok "finance:reconcile-wallets --sync: $(grep -o 'Carteiras auditadas.*' "$WORK/reconcile.out")"
else
    cat "$WORK/reconcile.out"
    ko "finance:reconcile-wallets --sync encontrou divergências"
fi

log "Resultado"
if [[ "$FAILURES" -gt 0 ]]; then
    echo "  $FAILURES verificação(ões) falharam."
    exit 1
fi
echo "  Todas as verificações passaram."
