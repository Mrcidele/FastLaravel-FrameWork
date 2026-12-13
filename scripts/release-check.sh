#!/usr/bin/env bash
# Auditoria de release: lint, testes, higiene do git e sintaxe dos artefatos de deploy.
#
#   make release-check            (ou ./scripts/release-check.sh)
#
# Roda todas as etapas mesmo que uma falhe e termina com um relatório. Exit 1 se alguma falhar.
# Etapa sem a ferramenta necessária aparece como PULADA, com o motivo (não reprova o release).
# Não baixa nada: openapi-spec-validator, docker e PyYAML são usados se estiverem instalados.
set -uo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
cd "$ROOT" || exit 2

LOGS=$(mktemp -d "${TMPDIR:-/tmp}/release-check.XXXXXX")
trap 'rm -rf "$LOGS"' EXIT

if [ -t 1 ]; then GREEN=$'\033[32m' RED=$'\033[31m' YELLOW=$'\033[33m' BOLD=$'\033[1m' RESET=$'\033[0m'
else GREEN='' RED='' YELLOW='' BOLD='' RESET=''; fi

NAMES=() STATUSES=() DETAILS=() TIMES=()
FAILED=0

record() { # nome status detalhe segundos
    NAMES+=("$1") STATUSES+=("$2") DETAILS+=("$3") TIMES+=("$4")
    case $2 in
        OK) printf '%s[ OK ]%s %s (%ss) %s\n' "$GREEN" "$RESET" "$1" "$4" "$3" ;;
        PULADA) printf '%s[PULA]%s %s: %s\n' "$YELLOW" "$RESET" "$1" "$3" ;;
        *) FAILED=1; printf '%s[FALHA]%s %s (%ss): %s\n' "$RED" "$RESET" "$1" "$4" "$3" ;;
    esac
}

# step <nome> <função>: a função devolve 0 (ok), 1 (falha) ou 3 (pulada) e escreve o detalhe em $LOGS/detail.
step() {
    local name=$1 fn=$2 started=$SECONDS status
    printf '%s==> %s%s\n' "$BOLD" "$name" "$RESET"
    : > "$LOGS/detail"
    "$fn" > "$LOGS/$fn.log" 2>&1
    status=$?
    local detail
    detail=$(tr '\n' ' ' < "$LOGS/detail" | sed 's/ *$//')
    case $status in
        0) record "$name" OK "$detail" $((SECONDS - started)) ;;
        3) record "$name" PULADA "$detail" $((SECONDS - started)) ;;
        *)
            record "$name" FALHOU "${detail:-veja a saída abaixo}" $((SECONDS - started))
            tail -n 40 "$LOGS/$fn.log" | sed 's/^/    /'
            ;;
    esac
}

detail() { printf '%s\n' "$*" >> "$LOGS/detail"; }

# --- 1. Lint -------------------------------------------------------------------------------------

lint() {
    make --no-print-directory lint-all || return 1
    detail "clippy -D warnings (2 crates), pint --test, phpstan nível 8$(grep -q '^tsc --noEmit' "$LOGS/lint.log" && echo ', tsc --noEmit')"
}

# --- 2. Testes -----------------------------------------------------------------------------------

tests() {
    make --no-print-directory test-all || return 1
    local log=$LOGS/tests.log rust php ts
    rust=$(grep -E '^test result: ok\. [0-9]+ passed' "$log" | awk '{s += $4} END {print s + 0}')
    # PHPUnit: resumo do Collision ("Tests: 5 skipped, 153 passed") ou JSON de agente ("passed":153,"skipped":5).
    php=$(grep -E '^ *Tests: ' "$log" | tail -1 | sed -E 's/^ *Tests: *//; s/ *\(.*//')
    if [ -z "$php" ]; then
        php=$(grep -oE '"tool":"phpunit".*' "$log" | tail -1 | sed -E 's/.*"passed":([0-9]+).*/\1 passed/')
        grep -oE '"tool":"phpunit".*"skipped":[0-9]+' "$log" > /dev/null \
            && php="$php, $(grep -oE '"tool":"phpunit".*' "$log" | tail -1 | sed -E 's/.*"skipped":([0-9]+).*/\1/') skipped"
    fi
    ts=$(grep -E '^(#|ℹ) pass [0-9]+' "$log" | awk '{print $3}' | tail -1)
    detail "Rust ${rust} passed; PHPUnit ${php:-?}; SDK TS ${ts:-?} passed"
}

# --- 3. Segurança estática do que está no git ---------------------------------------------------

tracked_files() { git ls-files -z; }

security() {
    local problems=0 count
    count=$(git ls-files | wc -l | tr -d ' ')

    # .env reais (só o .env.example é versionado).
    local envs
    envs=$(git ls-files | grep -E '(^|/)\.env($|\.)' | grep -vE '(^|/)\.env\.example$')
    if [ -n "$envs" ]; then echo "Arquivos .env rastreados:"; echo "$envs"; problems=1; fi

    # Chaves privadas: pelo conteúdo (PEM/OpenSSH/PGP) e pelo nome.
    local keys
    keys=$( { git grep -lIE -e '-----BEGIN ([A-Z0-9]+ )*PRIVATE KEY( BLOCK)?-----' -- . ;
              git ls-files | grep -E '(^|/)(id_(rsa|dsa|ecdsa|ed25519)|[^/]+\.(pem|key|p12|pfx|jks|keystore))$' ; } | sort -u)
    if [ -n "$keys" ]; then echo "Possíveis chaves privadas rastreadas:"; echo "$keys"; problems=1; fi

    # Binários compilados: pela extensão e pelo cabeçalho (ELF, Mach-O, PE).
    local binaries=() file magic
    while IFS= read -r -d '' file; do
        [ -f "$file" ] || continue
        case $file in *.so|*.so.*|*.dylib|*.dll|*.a|*.o|*.exe) binaries+=("$file"); continue ;; esac
        magic=$(head -c 4 "$file" | od -An -tx1 | tr -d ' \n')
        case $magic in 7f454c46|cffaedfe|cefaedfe|feedfacf|feedface|4d5a*) binaries+=("$file") ;; esac
    done < <(tracked_files)
    if [ ${#binaries[@]} -gt 0 ]; then echo "Binários rastreados:"; printf '%s\n' "${binaries[@]}"; problems=1; fi

    [ $problems -eq 0 ] || return 1
    detail "${count} arquivos rastreados: nenhum .env real, chave privada ou binário (.so/ELF)"
}

# --- 4. Sintaxe dos artefatos de deploy ---------------------------------------------------------

python_has() { python3 -c "import $1" > /dev/null 2>&1; }

compose() {
    # Valores fictícios só para a interpolação das variáveis obrigatórias (:?); nada sobe.
    local vars=(APP_KEY=release-check DB_PASSWORD=release-check LEDGER_HMAC_KEYS='{"1":"release-check"}' API_SIGNING_SECRET=release-check)
    if command -v docker > /dev/null 2>&1 && docker compose version > /dev/null 2>&1; then
        env "${vars[@]}" docker compose -f docker-compose.yml config --quiet || return 1
        env "${vars[@]}" docker compose -f docker-compose.yml --profile observability config --quiet || return 1
        local services
        services=$(env "${vars[@]}" docker compose -f docker-compose.yml --profile observability config --services | sort | tr '\n' ' ')
        detail "docker compose config (padrão e --profile observability): ${services% }"
        return 0
    fi
    python_has yaml || { detail "sem docker compose e sem PyYAML"; return 3; }
    python3 - <<'PY' || return 1
import sys, yaml
doc = yaml.safe_load(open("docker-compose.yml"))
services = doc.get("services") or {}
missing = {"app", "postgres", "redis"} - set(services)
if missing:
    sys.exit(f"serviços ausentes: {sorted(missing)}")
for name in ("prometheus", "grafana"):
    if "observability" not in (services.get(name, {}).get("profiles") or []):
        sys.exit(f"{name} precisa estar no profile observability")
PY
    detail "YAML válido (PyYAML; docker compose ausente), app/postgres/redis + prometheus/grafana no profile"
}

supervisord_conf() {
    local summary
    summary=$(python3 - <<'PY'

import configparser, os, re, shlex, sys

parser = configparser.RawConfigParser(strict=True, interpolation=None)
try:
    parser.read_file(open("docker/supervisord.conf"))
except configparser.Error as error:
    sys.exit(f"sintaxe inválida: {error}")

if not parser.has_section("supervisord"):
    sys.exit("seção [supervisord] ausente")
programs = [s for s in parser.sections() if s.startswith("program:")]
if not programs:
    sys.exit("nenhum [program:*]")

env_pair = re.compile(r'^\s*[A-Za-z_][A-Za-z0-9_]*=("[^"]*"|[^,"]*)\s*$')
for section in programs:
    command = parser.get(section, "command", fallback="").strip()
    if not command:
        sys.exit(f"[{section}] sem command")
    for token in shlex.split(command):
        # Caminhos da imagem (/var/www/html) que vêm do repositório precisam existir; binários de target/ são compilados no build.
        if token.startswith("/var/www/html/") and "/target/" not in token:
            local = token.removeprefix("/var/www/html/")
            if not os.path.exists(local):
                sys.exit(f"[{section}] referencia {token}, ausente no repositório")
    environment = parser.get(section, "environment", fallback="")
    for pair in filter(None, re.split(r',(?=(?:[^"]*"[^"]*")*[^"]*$)', environment)):
        if not env_pair.match(pair):
            sys.exit(f"[{section}] environment inválido: {pair!r}")
    for key in ("numprocs", "priority", "startsecs"):
        if parser.has_option(section, key) and not parser.get(section, key).isdigit():
            sys.exit(f"[{section}] {key} não numérico")

print(f"{len(programs)} programas ({', '.join(p.removeprefix('program:') for p in programs)})")
PY
    ) || return 1
    detail "INI válido, ${summary}, commands com caminhos existentes e environment bem formado"
}

openapi() {
    if python_has openapi_spec_validator; then
        python3 -m openapi_spec_validator docs/openapi.yaml || return 1
        detail "openapi-spec-validator: OpenAPI 3.1 válido"
        return 0
    fi
    python_has yaml || { detail "sem openapi-spec-validator e sem PyYAML (pip install openapi-spec-validator)"; return 3; }
    python3 - <<'PY' || return 1
import sys, yaml
doc = yaml.safe_load(open("docs/openapi.yaml"))
if not str(doc.get("openapi", "")).startswith("3.1"):
    sys.exit("campo openapi deve ser 3.1.x")
if not doc.get("paths"):
    sys.exit("paths vazio")
PY
    detail "YAML válido, openapi 3.1 e paths (validação completa exige openapi-spec-validator)"
}

# --- Execução ------------------------------------------------------------------------------------

STARTED=$SECONDS
printf '%sRelease check — %s @ %s%s\n\n' "$BOLD" "$(git rev-parse --abbrev-ref HEAD 2>/dev/null)" "$(git rev-parse --short HEAD 2>/dev/null)" "$RESET"

step "1. Lint (make lint-all)" lint
step "2. Testes (make test-all)" tests
step "3. Segurança: git ls-files" security
step "4a. Sintaxe: docker-compose.yml" compose
step "4b. Sintaxe: docker/supervisord.conf" supervisord_conf
step "4c. Sintaxe: docs/openapi.yaml" openapi

printf '\n%sRelatório%s\n' "$BOLD" "$RESET"
for i in "${!NAMES[@]}"; do
    name=${NAMES[$i]}
    # printf conta bytes: conta caracteres sem os bytes de continuação UTF-8 (independe do locale).
    chars=$(printf '%s' "$name" | LC_ALL=C tr -d '\200-\277' | wc -c | tr -d ' ')
    printf '  %-8s %s%*s %5ss  %s\n' "${STATUSES[$i]}" "$name" $((38 - chars)) '' "${TIMES[$i]}" "${DETAILS[$i]}"
done
if [ -n "$(git status --porcelain 2>/dev/null)" ]; then
    printf '  %sAviso:%s árvore de trabalho com alterações não commitadas (a auditoria vale para o estado local).\n' "$YELLOW" "$RESET"
fi
printf '  Tempo total: %ss\n\n' $((SECONDS - STARTED))

if [ $FAILED -ne 0 ]; then
    printf '%sRELEASE REPROVADO%s\n' "$RED" "$RESET"
    exit 1
fi
printf '%sRELEASE APROVADO%s\n' "$GREEN" "$RESET"
