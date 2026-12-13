#!/usr/bin/env bash
# Production Readiness Gate: prova empírica de segurança, contenção e resiliência.
#
#   make production-audit                       # SQLite (banco temporário)
#   AUDIT_DB_HOST=127.0.0.1 AUDIT_DB_DATABASE=fl_audit AUDIT_DB_USERNAME=fl AUDIT_DB_PASSWORD=fl make production-audit
#
# Fases:
#   1. RedTeamSecurityAuditTest + suíte completa (PostgreSQL se AUDIT_DB_HOST estiver definido, senão SQLite)
#   2. stack própria: edge_gateway (AUDIT_GATEWAY_PORT, 8080) → Laravel (AUDIT_LARAVEL_PORT, 8000) + queue:work
#   3. hot-wallet: AUDIT_HOT_REQUESTS (100) transferências assinadas e simultâneas para UMA carteira; p50/p95/p99
#      e, no fim, finance:reconcile-wallets --sync com 0 centavos de divergência e 0 violações da cadeia HMAC
#   4. caos: derruba o Laravel sob tráfego, exige 503 + Retry-After imediato da borda, religa e exige 200
#
# ATENÇÃO: com AUDIT_DB_*, o banco é APAGADO (RefreshDatabase e migrate:fresh). Use um banco descartável.
# Segredos, chaves HMAC e tokens são gerados por execução e nunca impressos. Exit 1 se qualquer verificação falhar.
set -uo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
cd "$ROOT" || exit 2

GATEWAY_PORT=${AUDIT_GATEWAY_PORT:-8080}
LARAVEL_PORT=${AUDIT_LARAVEL_PORT:-8000}
HOT_REQUESTS=${AUDIT_HOT_REQUESTS:-100}
BALANCE=${AUDIT_BALANCE:-100000}
TRAFFIC_LOOPS=${AUDIT_TRAFFIC_LOOPS:-4}
CB_THRESHOLD=3
CB_OPEN_MS=2000
GATEWAY_BIN="$ROOT/rust/edge_gateway/target/release/edge_gateway"
ENGINE_LIB="$ROOT/rust/ledger_engine/target/release/libledger_engine.so"
GATEWAY="http://127.0.0.1:$GATEWAY_PORT"
TRANSFERS_PATH=/api/v1/transfers

if [ -t 1 ]; then GREEN=$'\033[32m' RED=$'\033[31m' BOLD=$'\033[1m' RESET=$'\033[0m'
else GREEN='' RED='' BOLD='' RESET=''; fi

WORK=$(mktemp -d "${TMPDIR:-/tmp}/production-audit.XXXXXX")
LARAVEL_PID='' WORKER_PID='' GATEWAY_PID=''
TRAFFIC_PIDS=()
FAILURES=0
declare -A R # métricas do relatório

stop_group() { # pid: encerra o processo e o grupo dele (php -S com workers)
    [ -n "$1" ] || return 0
    kill -TERM -- "-$1" 2>/dev/null || { pkill -TERM -P "$1" 2>/dev/null; kill -TERM "$1" 2>/dev/null; }
    wait "$1" 2>/dev/null || true
}

cleanup() {
    rm -f "$WORK/traffic.on"
    for pid in "${TRAFFIC_PIDS[@]}"; do kill "$pid" 2>/dev/null; done
    stop_group "$GATEWAY_PID"; stop_group "$WORKER_PID"; stop_group "$LARAVEL_PID"
    rm -f "$WORK/accounts.json" "$WORK"/hot/*.curl # tokens e assinaturas
    if [ "$FAILURES" -gt 0 ]; then
        local keep="$ROOT/storage/logs/production-audit-$(date +%Y%m%d-%H%M%S)"
        mkdir -p "$keep" && cp "$WORK"/*.log "$keep"/ 2>/dev/null && echo "Logs da execução: $keep"
    fi
    rm -rf "$WORK"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

phase() { printf '\n%s== %s%s\n' "$BOLD" "$*" "$RESET"; }
ok() { printf '  %sOK%s    %s\n' "$GREEN" "$RESET" "$*"; }
ko() { printf '  %sFALHA%s %s\n' "$RED" "$RESET" "$*"; FAILURES=$((FAILURES + 1)); }
check() { if [ "$1" = "$2" ]; then ok "$3 ($1)"; else ko "$3: esperado $2, obtido $1"; fi; }
abort() { ko "$*"; report; exit 1; }
now_us() { echo "${EPOCHREALTIME/./}"; }
uuid4() { local h; h=$(openssl rand -hex 16); printf '%s-%s-4%s-%x%s-%s\n' "${h:0:8}" "${h:8:4}" "${h:13:3}" $(( (16#${h:16:1} & 3) | 8 )) "${h:17:3}" "${h:20:12}"; }
sign() { printf '%s' "$1.$2.$3.$4" | openssl dgst -sha256 -hmac "$API_SIGNING_SECRET" | awk '{print $NF}'; }

# Percentis por nearest-rank sobre uma coluna em segundos → ms com 1 casa.
percentile_ms() { # arquivo quantil
    sort -n "$1" | awk -v q="$2" '{ v[NR] = $1 } END { if (!NR) { print "0.0"; exit } i = int(NR * q); if (i < NR * q) i++; if (i < 1) i = 1; printf "%.1f", v[i] * 1000 }'
}

wait_http() { # url segundos
    local deadline=$((SECONDS + $2))
    while [ $SECONDS -lt "$deadline" ]; do
        curl -s -o /dev/null --max-time 1 "$1" && return 0
        sleep 0.1
    done
    return 1
}

port_busy() { curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$1/"; }

phpunit_summary() { # log → "N passed, M skipped"
    local line
    line=$(grep -E '^ *Tests: ' "$1" | tail -1 | sed -E 's/^ *Tests: *//; s/ *\(.*//')
    if [ -z "$line" ]; then
        line=$(grep -oE '"tool":"phpunit".*' "$1" | tail -1 | sed -E 's/.*"tests":([0-9]+),"passed":([0-9]+).*/\2 de \1 passed/')
        grep -qE '"tool":"phpunit".*"skipped":[0-9]+' "$1" \
            && line="$line, $(grep -oE '"tool":"phpunit".*' "$1" | tail -1 | sed -E 's/.*"skipped":([0-9]+).*/\1/') skipped"
    fi
    echo "${line:-?}"
}

report() {
    phase "Relatório numérico"
    local keys=(
        "Banco" "Motor do ledger"
        "Red Team" "Suíte completa"
        "Hot-wallet: requisições" "Hot-wallet: 201" "Hot-wallet: duração" "Hot-wallet: vazão"
        "Hot-wallet: p50" "Hot-wallet: p95" "Hot-wallet: p99" "Hot-wallet: máx"
        "Hot-wallet: saldo destino" "Soma dos saldos" "Reconciliação: carteiras" "Reconciliação: divergência"
        "Reconciliação: violações HMAC"
        "Caos: falhas até abrir" "Caos: abertura após queda" "Caos: sondas Half-Open" "Caos: 503 servidos" "Caos: latência do 503"
        "Caos: Retry-After" "Caos: 200 durante a queda" "Caos: recuperação após religar" "Caos: não-200 após recuperar"
        "Caos: estado final do breaker" "Pós-caos: transferência" "Pós-caos: reconciliação"
    )
    local key
    for key in "${keys[@]}"; do
        [ -n "${R[$key]:-}" ] || continue
        # printf conta bytes: preenche pela contagem de caracteres (sem os bytes de continuação UTF-8).
        printf '  %s%*s %s\n' "$key" $((34 - $(printf '%s' "$key" | LC_ALL=C tr -d '\200-\277' | wc -c))) '' "${R[$key]}"
    done
    echo
    if [ "$FAILURES" -eq 0 ]; then
        printf '%sPRODUCTION READINESS: APROVADO%s\n' "$GREEN" "$RESET"
    else
        printf '%sPRODUCTION READINESS: REPROVADO (%d falha(s))%s\n' "$RED" "$FAILURES" "$RESET"
    fi
}

# ---------------------------------------------------------------------------------------------------
phase "0. Pré-requisitos"
[ "${APP_ENV:-}" = production ] && abort "APP_ENV=production: a auditoria apaga e recria o banco."
for tool in php curl jq openssl awk; do command -v "$tool" > /dev/null || abort "ferramenta ausente: $tool"; done
[ -x "$GATEWAY_BIN" ] && [ -f "$ENGINE_LIB" ] || abort "binários Rust ausentes: rode 'make build-rust'."
for port in "$GATEWAY_PORT" "$LARAVEL_PORT"; do
    port_busy "$port" && abort "porta $port em uso (pare o 'make dev' ou ajuste AUDIT_GATEWAY_PORT/AUDIT_LARAVEL_PORT)."
done

if [ -n "${AUDIT_DB_HOST:-}" ]; then
    DB_ENV=(DB_CONNECTION=pgsql DB_HOST="$AUDIT_DB_HOST" DB_READ_HOST="$AUDIT_DB_HOST" DB_PORT="${AUDIT_DB_PORT:-5432}"
        DB_DATABASE="${AUDIT_DB_DATABASE:-fl_audit}" DB_USERNAME="${AUDIT_DB_USERNAME:-postgres}" DB_PASSWORD="${AUDIT_DB_PASSWORD:-}")
    PG_VERSION=$(env "${DB_ENV[@]}" php -r '
        try {
            $pdo = new PDO(sprintf("pgsql:host=%s;port=%s;dbname=%s", getenv("DB_HOST"), getenv("DB_PORT"), getenv("DB_DATABASE")),
                getenv("DB_USERNAME"), getenv("DB_PASSWORD"), [PDO::ATTR_TIMEOUT => 3]);
            echo $pdo->query("SHOW server_version")->fetchColumn();
        } catch (Throwable $e) { fwrite(STDERR, $e->getMessage()); exit(1); }' 2> "$WORK/pg-probe.log") \
        || abort "PostgreSQL inacessível em $AUDIT_DB_HOST ($(head -c 200 "$WORK/pg-probe.log"))."
    R[Banco]="PostgreSQL $PG_VERSION (${AUDIT_DB_DATABASE:-fl_audit}, recriado)"
    case $PG_VERSION in 16*) ;; *) echo "  aviso: o alvo de produção é PostgreSQL 16 (servidor: $PG_VERSION)" ;; esac
    PHP_WORKERS=${AUDIT_PHP_WORKERS:-8}
    TEST_ENV=("${DB_ENV[@]}")
else
    touch "$WORK/audit.sqlite"
    DB_ENV=(DB_CONNECTION=sqlite DB_DATABASE="$WORK/audit.sqlite")
    R[Banco]="SQLite (temporário; escritas serializadas, 1 worker HTTP)"
    PHP_WORKERS=1 # o SQLite não aceita escritores concorrentes: as requisições enfileiram no php -S
    TEST_ENV=() # testes no SQLite em memória do phpunit.xml
fi
php -r 'exit(function_exists("pcntl_fork") ? 0 : 1);' || PHP_WORKERS=1
ok "${R[Banco]}; workers HTTP: $PHP_WORKERS; gateway :$GATEWAY_PORT → Laravel :$LARAVEL_PORT"

# ---------------------------------------------------------------------------------------------------
phase "1. Red Team + suíte completa"
TEST_FLAGS=()
[ -n "${AUDIT_DB_HOST:-}" ] && TEST_FLAGS=(--fail-on-skipped) # no PostgreSQL nenhum teste pode ser pulado
if env "${TEST_ENV[@]}" php artisan test --filter=RedTeamSecurityAuditTest > "$WORK/redteam.log" 2>&1; then
    R[Red Team]=$(phpunit_summary "$WORK/redteam.log"); ok "RedTeamSecurityAuditTest: ${R[Red Team]}"
else
    R[Red Team]="FALHOU"; ko "RedTeamSecurityAuditTest"; tail -n 30 "$WORK/redteam.log" | sed 's/^/    /'
fi
if env "${TEST_ENV[@]}" php artisan test "${TEST_FLAGS[@]}" > "$WORK/suite.log" 2>&1; then
    R[Suíte completa]=$(phpunit_summary "$WORK/suite.log"); ok "suíte completa: ${R[Suíte completa]}"
else
    R[Suíte completa]="FALHOU"; ko "suíte completa"; tail -n 30 "$WORK/suite.log" | sed 's/^/    /'
fi

# ---------------------------------------------------------------------------------------------------
phase "2. Stack: edge_gateway + Laravel + queue:work"
# Configuração só por variáveis de ambiente (prevalecem sobre o .env); o cache de config fica num caminho vazio.
export "${DB_ENV[@]}"
export APP_ENV=local APP_DEBUG=false APP_URL="$GATEWAY" APP_KEY="base64:$(openssl rand -base64 32)"
export APP_CONFIG_CACHE="$WORK/config.php" APP_ROUTES_CACHE="$WORK/routes.php" APP_EVENTS_CACHE="$WORK/events.php"
export LOG_CHANNEL=json_structured LOG_JSON_STREAM="$WORK/laravel.log" LOG_LEVEL=info
export QUEUE_CONNECTION=database CACHE_STORE=file SESSION_DRIVER=array MAIL_MAILER=array BROADCAST_CONNECTION=log BCRYPT_ROUNDS=4
export LEDGER_HMAC_KEYS="{\"1\":\"base64:$(openssl rand -base64 32)\"}" LEDGER_HMAC_CURRENT_VERSION=1
export LEDGER_ENGINE_NATIVE=true LEDGER_ENGINE_PATH="$ENGINE_LIB"
export API_SIGNING_SECRET DEPOSIT_WEBHOOK_SECRET WEBHOOK_TARGET_URL='' WEBHOOK_SIGNING_SECRET=''
API_SIGNING_SECRET=$(openssl rand -hex 32)
DEPOSIT_WEBHOOK_SECRET=$(openssl rand -hex 32)

php artisan migrate:fresh --force --no-ansi > "$WORK/migrate.log" 2>&1 || { tail -n 20 "$WORK/migrate.log"; abort "migrate:fresh falhou"; }
if [ -z "${AUDIT_DB_HOST:-}" ]; then
    # WAL é persistente no arquivo: leitores (queue:work) não bloqueiam o escritor HTTP.
    php -r '(new PDO("sqlite:".$argv[1]))->exec("PRAGMA journal_mode=WAL");' -- "$WORK/audit.sqlite"
fi

start_laravel() {
    (cd public && PHP_CLI_SERVER_WORKERS=$PHP_WORKERS exec setsid php -S "127.0.0.1:$LARAVEL_PORT" \
        "$ROOT/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php") >> "$WORK/laravel-http.log" 2>&1 &
    LARAVEL_PID=$!
    wait_http "http://127.0.0.1:$LARAVEL_PORT/up" 20
}

start_laravel || abort "Laravel não subiu em :$LARAVEL_PORT"
EDGE_LISTEN="127.0.0.1:$GATEWAY_PORT" EDGE_UPSTREAM="127.0.0.1:$LARAVEL_PORT" \
    EDGE_RATE_BURST=100000 EDGE_RATE_PER_SEC=100000 EDGE_UPSTREAM_CONNECT_TIMEOUT_MS=500 \
    EDGE_CB_FAILURE_THRESHOLD=$CB_THRESHOLD EDGE_CB_OPEN_MS=$CB_OPEN_MS EDGE_CB_MIN_REQUESTS=100000 \
    setsid "$GATEWAY_BIN" >> "$WORK/gateway.log" 2>&1 &
GATEWAY_PID=$!
wait_http "$GATEWAY/up" 10 || abort "edge_gateway não subiu em :$GATEWAY_PORT"
ok "Laravel (php -S, $PHP_WORKERS worker(s)) e edge_gateway no ar"

ACCOUNTS="$WORK/accounts.json"
php artisan dev:load-fixtures --users=$((HOT_REQUESTS + 1)) --balance="$BALANCE" --output="$ACCOUNTS" --ttl=60 --no-ansi \
    > "$WORK/fixtures.log" 2>&1 || { tail -n 20 "$WORK/fixtures.log"; abort "dev:load-fixtures falhou"; }
# Jobs do cadastro (carteira, boas-vindas) drenados antes: a contenção mede só as transferências.
php artisan queue:work --stop-when-empty --no-ansi > "$WORK/queue-drain.log" 2>&1 || abort "falha ao drenar a fila"
setsid php artisan queue:work --sleep=1 --tries=3 --no-ansi >> "$WORK/queue.log" 2>&1 &
WORKER_PID=$!
sleep 0.5
kill -0 "$WORKER_PID" 2>/dev/null || abort "queue:work não subiu"
ok "$((HOT_REQUESTS + 1)) contas com $BALANCE centavos cada (via depósito no ledger); queue:work no ar"

mapfile -t IDS < <(jq -r '.[].user_id' "$ACCOUNTS")
mapfile -t TOKENS < <(jq -r '.[].token' "$ACCOUNTS")

reconcile() { # prefixo do relatório → define R e retorna 0 se limpo
    local out=$WORK/reconcile-$1.log status
    php artisan finance:reconcile-wallets --sync --no-ansi > "$out" 2>&1
    status=$?
    RECONCILE_WALLETS=$(grep -oE 'Carteiras auditadas: [0-9]+' "$out" | grep -oE '[0-9]+$')
    RECONCILE_ENGINE=$(grep -oE 'motor: [a-z_-]+' "$out" | sed 's/motor: //')
    RECONCILE_DISCREPANCIES=$(grep -oE 'Divergências encontradas: [0-9]+' "$out" | grep -oE '[0-9]+$')
    RECONCILE_VIOLATIONS=$(grep -oE 'Cadeias de hash violadas: [0-9]+' "$out" | grep -oE '[0-9]+$')
    # Soma de |diferença| da tabela de divergências (5ª coluna), em centavos.
    RECONCILE_CENTS=$(awk -F'|' '/Divergências encontradas/ { t = 1; next } /Cadeias de hash/ { t = 0 }
        t && NF >= 7 && $6 ~ /^ *-?[0-9]+ *$/ { d = $6 + 0; s += (d < 0 ? -d : d) } END { print s + 0 }' "$out")
    RECONCILE_DISCREPANCIES=${RECONCILE_DISCREPANCIES:-0} RECONCILE_VIOLATIONS=${RECONCILE_VIOLATIONS:-0}
    return $status
}

# ---------------------------------------------------------------------------------------------------
phase "3. Hot-wallet: $HOT_REQUESTS transferências simultâneas → carteira do usuário ${IDS[0]}"
HOT_ID=${IDS[0]}
mkdir -p "$WORK/hot"
EXPECTED_SUM=0
TS=$(date +%s)
for i in $(seq 1 "$HOT_REQUESTS"); do
    amount=$((100 + i))
    EXPECTED_SUM=$((EXPECTED_SUM + amount))
    body="{\"to_user_id\":$HOT_ID,\"amount_cents\":$amount,\"description\":\"hot-wallet $i\"}"
    printf '%s' "$body" > "$WORK/hot/$i.body"
    # Assinado antes do disparo: a rajada é só curl, sem openssl no caminho crítico.
    cat > "$WORK/hot/$i.curl" <<EOF
url = "$GATEWAY$TRANSFERS_PATH"
request = "POST"
header = "Authorization: Bearer ${TOKENS[$i]}"
header = "Content-Type: application/json"
header = "Accept: application/json"
header = "Idempotency-Key: $(uuid4)"
header = "X-Timestamp: $TS"
header = "X-Signature: $(sign "$TS" POST "$TRANSFERS_PATH" "$body")"
header = "traceparent: 00-$(openssl rand -hex 16)-$(openssl rand -hex 8)-01"
data-binary = "@$WORK/hot/$i.body"
output = "$WORK/hot/$i.json"
max-time = 60
EOF
done

started=$(now_us)
seq 1 "$HOT_REQUESTS" | xargs -P "$HOT_REQUESTS" -I{} curl -s -K "$WORK/hot/{}.curl" -w '%{http_code} %{time_total}\n' > "$WORK/hot-results.txt"
elapsed_us=$(( $(now_us) - started ))

created=$(awk '$1 == 201' "$WORK/hot-results.txt" | wc -l | tr -d ' ')
awk '{print $2}' "$WORK/hot-results.txt" > "$WORK/hot-times.txt"
R[Hot-wallet: requisições]="$HOT_REQUESTS simultâneas (xargs -P $HOT_REQUESTS), destino único"
R[Hot-wallet: 201]="$created/$HOT_REQUESTS ($(awk '{print $1}' "$WORK/hot-results.txt" | sort | uniq -c | awk '{printf "%s×%s ", $1, $2}' | sed 's/ $//'))"
R[Hot-wallet: duração]="$(awk -v u="$elapsed_us" 'BEGIN { printf "%.0f ms", u / 1000 }')"
R[Hot-wallet: vazão]="$(awk -v n="$HOT_REQUESTS" -v u="$elapsed_us" 'BEGIN { printf "%.1f transferências/s", n / (u / 1e6) }')"
R[Hot-wallet: p50]="$(percentile_ms "$WORK/hot-times.txt" 0.50) ms"
R[Hot-wallet: p95]="$(percentile_ms "$WORK/hot-times.txt" 0.95) ms"
R[Hot-wallet: p99]="$(percentile_ms "$WORK/hot-times.txt" 0.99) ms"
R[Hot-wallet: máx]="$(percentile_ms "$WORK/hot-times.txt" 1) ms"
check "$created" "$HOT_REQUESTS" "transferências criadas (201)"
references=$(cat "$WORK"/hot/*.json 2>/dev/null | jq -r '.data.reference_id // empty' | sort -u | wc -l | tr -d ' ')
check "$references" "$HOT_REQUESTS" "reference_id distintos"
printf '  latência  p50 %s · p95 %s · p99 %s · máx %s · %s\n' "${R[Hot-wallet: p50]}" "${R[Hot-wallet: p95]}" "${R[Hot-wallet: p99]}" "${R[Hot-wallet: máx]}" "${R[Hot-wallet: vazão]}"

wallet_balance() { # token
    curl -s --max-time 10 "$GATEWAY/api/v1/wallet" -H "Authorization: Bearer $1" -H 'Accept: application/json' | jq -r '.data.balance_cents // "erro"'
}

hot_balance=$(wallet_balance "${TOKENS[0]}")
check "$hot_balance" "$((BALANCE + EXPECTED_SUM))" "saldo da carteira destino (inicial + soma enviada)"
R[Hot-wallet: saldo destino]="$hot_balance centavos (esperado $((BALANCE + EXPECTED_SUM)))"

total=0
for token in "${TOKENS[@]}"; do total=$((total + $(wallet_balance "$token"))); done
check "$total" "$(( (HOT_REQUESTS + 1) * BALANCE ))" "soma de todos os saldos conservada"
R[Soma dos saldos]="$total centavos (esperado $(( (HOT_REQUESTS + 1) * BALANCE )))"

reconcile hot && ok "finance:reconcile-wallets --sync: nenhuma divergência" || ko "finance:reconcile-wallets --sync falhou"
check "$RECONCILE_CENTS" 0 "centavos de divergência"
check "$RECONCILE_VIOLATIONS" 0 "violações da cadeia HMAC"
check "$RECONCILE_ENGINE" rust-ffi "motor do ledger"
R[Motor do ledger]=$RECONCILE_ENGINE
R[Reconciliação: carteiras]="$RECONCILE_WALLETS auditadas"
R[Reconciliação: divergência]="$RECONCILE_CENTS centavos ($RECONCILE_DISCREPANCIES carteira(s))"
R[Reconciliação: violações HMAC]=$RECONCILE_VIOLATIONS

# ---------------------------------------------------------------------------------------------------
phase "4. Caos: queda do Laravel sob tráfego ($TRAFFIC_LOOPS clientes contínuos)"
traffic_loop() { # n
    while [ -e "$WORK/traffic.on" ]; do
        line=$(curl -s -o /dev/null --max-time 3 -w '%{http_code} %{time_total} %header{retry-after}' "$GATEWAY/up")
        echo "$(now_us) $line" >> "$WORK/traffic-$1.txt"
        sleep 0.02
    done
}
touch "$WORK/traffic.on"
for n in $(seq 1 "$TRAFFIC_LOOPS"); do traffic_loop "$n" & TRAFFIC_PIDS+=($!); done
sleep 1

KILL_AT=$(now_us)
stop_group "$LARAVEL_PID"; LARAVEL_PID=''
port_busy "$LARAVEL_PORT" && ko "Laravel continua respondendo após o kill"
# Fica fora do ar por mais que o período aberto: a sonda do Half-Open falha e o circuito reabre.
sleep "$(awk -v ms=$CB_OPEN_MS 'BEGIN { print ms / 1000 + 1 }')"
UP_AT=$(now_us)
start_laravel || ko "Laravel não voltou em :$LARAVEL_PORT"
deadline=$((SECONDS + 15))
until cat "$WORK"/traffic-*.txt | awk -v t="$UP_AT" '$1 > t && $2 == 200 { f = 1 } END { exit !f }' || [ $SECONDS -ge $deadline ]; do sleep 0.1; done
sleep 1
rm -f "$WORK/traffic.on"
for pid in "${TRAFFIC_PIDS[@]}"; do wait "$pid" 2>/dev/null; done
TRAFFIC_PIDS=()

sort -n "$WORK"/traffic-*.txt > "$WORK/traffic.txt"
read -r before_total before_ok < <(awk -v k="$KILL_AT" '$1 < k { n++; if ($2 == 200) o++ } END { print n + 0, o + 0 }' "$WORK/traffic.txt")
read -r first_503 failures_before_open < <(awk -v k="$KILL_AT" '$1 >= k && $2 == 503 { print $1, f + 0; found = 1; exit } $1 >= k && $2 != 200 { f++ } END { if (!found) print "none", f + 0 }' "$WORK/traffic.txt")
read -r served_503 latency_503 retry_ok < <(awk -v k="$KILL_AT" -v u="$UP_AT" '$1 >= k && $2 == 503 { n++; s += $3; if ($4 ~ /^[0-9]+$/ && $4 >= 1) r++ } END { printf "%d %.1f %d\n", n, (n ? s / n * 1000 : 0), r + 0 }' "$WORK/traffic.txt")
retry_values=$(awk -v k="$KILL_AT" '$1 >= k && $2 == 503 { print $4 }' "$WORK/traffic.txt" | sort -u | tr '\n' ' ' | sed 's/ $//')
ok_while_down=$(awk -v k="$KILL_AT" -v u="$UP_AT" '$1 > k + 100000 && $1 < u && $2 == 200' "$WORK/traffic.txt" | wc -l | tr -d ' ')
# Falhas que chegaram ao upstream depois de o circuito abrir: só as sondas do Half-Open (uma por período aberto).
probes=$(awk -v f="${first_503:-0}" -v u="$UP_AT" '$1 > f && $1 < u && $2 != 200 && $2 != 503' "$WORK/traffic.txt" | wc -l | tr -d ' ')
read -r first_200 non_200_after < <(awk -v u="$UP_AT" '$1 > u && $2 == 200 && !t { t = $1 } t && $1 > t && $2 != 200 { b++ } END { print (t ? t : "none"), b + 0 }' "$WORK/traffic.txt")

[ "$before_total" -gt 0 ] && check "$before_ok" "$before_total" "tráfego antes da queda: 200"
if [ "$first_503" != none ]; then
    open_ms=$(( (first_503 - KILL_AT) / 1000 ))
    R[Caos: abertura após queda]="$open_ms ms até o primeiro 503"
    if [ "$failures_before_open" -le $((CB_THRESHOLD + TRAFFIC_LOOPS)) ] && [ "$open_ms" -le 1000 ]; then
        ok "circuito aberto em $open_ms ms após $failures_before_open falha(s) do upstream (limiar $CB_THRESHOLD + $TRAFFIC_LOOPS em voo)"
    else
        ko "abertura lenta: $open_ms ms, $failures_before_open falhas antes do 503"
    fi
else
    R[Caos: abertura após queda]="nunca"; ko "nenhum 503 do circuit breaker após a queda"
fi
R[Caos: falhas até abrir]="$failures_before_open (limiar $CB_THRESHOLD, $TRAFFIC_LOOPS clientes)"
R[Caos: 503 servidos]="$served_503 (rejeitados na borda, sem tocar o upstream)"
R[Caos: sondas Half-Open]="$probes falha(s) com o Laravel ainda fora (aberto ${CB_OPEN_MS} ms por vez)"
max_probes=$(( (3000 + CB_OPEN_MS) / CB_OPEN_MS + 1 ))
if [ "$probes" -le "$max_probes" ]; then ok "upstream poupado: $probes sonda(s) enquanto aberto (≤ $max_probes)"; else ko "upstream recebeu $probes requisições com o circuito aberto"; fi
R[Caos: latência do 503]="$latency_503 ms em média"
R[Caos: Retry-After]="${retry_values:-ausente} s ($retry_ok/$served_503 com o header)"
check "$retry_ok" "$served_503" "503 com Retry-After"
check "$ok_while_down" 0 "200 durante a queda"
R[Caos: 200 durante a queda]=$ok_while_down
if [ "$first_200" != none ]; then
    R[Caos: recuperação após religar]="$(( (first_200 - UP_AT) / 1000 )) ms até o primeiro 200"
    ok "recuperação automática em $(( (first_200 - UP_AT) / 1000 )) ms após religar o Laravel"
else
    R[Caos: recuperação após religar]="não recuperou"; ko "nenhum 200 após religar o Laravel"
fi
check "$non_200_after" 0 "respostas não-200 depois da recuperação"
R[Caos: não-200 após recuperar]=$non_200_after

metrics=$(curl -s --max-time 3 "$GATEWAY/edge/metrics")
state=$(awk '$1 == "edge_circuit_breaker_state" { print $2 }' <<< "$metrics")
upstream_errors=$(awk -F'[{}" ]+' '/^edge_upstream_errors_total\{/ && $NF > 0 { printf "%s%s=%s", (n++ ? ", " : ""), $3, $NF }' <<< "$metrics")
check "$state" 0 "edge_circuit_breaker_state (0 = closed)"
R[Caos: estado final do breaker]="closed (edge_circuit_breaker_state $state; edge_upstream_errors_total: ${upstream_errors:-nenhum})"

# Depois do caos, o caminho de escrita completo volta a funcionar e o ledger segue íntegro.
body="{\"to_user_id\":${IDS[1]},\"amount_cents\":1,\"description\":\"pos-caos\"}"
TS=$(date +%s)
post_status=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 -X POST "$GATEWAY$TRANSFERS_PATH" \
    -H "Authorization: Bearer ${TOKENS[0]}" -H 'Content-Type: application/json' -H 'Accept: application/json' \
    -H "Idempotency-Key: $(uuid4)" -H "X-Timestamp: $TS" -H "X-Signature: $(sign "$TS" POST "$TRANSFERS_PATH" "$body")" \
    --data-binary "$body")
check "$post_status" 201 "transferência assinada após o caos"
R[Pós-caos: transferência]=$post_status
reconcile post || true
check "$RECONCILE_CENTS/$RECONCILE_VIOLATIONS" 0/0 "reconciliação pós-caos (centavos/violações)"
R[Pós-caos: reconciliação]="$RECONCILE_CENTS centavos, $RECONCILE_VIOLATIONS violações em $RECONCILE_WALLETS carteiras"

report
[ "$FAILURES" -eq 0 ]
