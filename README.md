# FastLaravel-FrameWork

Carteira digital com ledger financeiro imutável. A arquitetura é híbrida:

- um **gateway de borda em Rust** protege o PHP;
- o **Laravel 13** concentra a regra de negócio;
- um **motor criptográfico em Rust** é chamado via FFI.

A persistência fica no **PostgreSQL 16** (ledger particionado por mês) e no **Redis 7**.

As regras obrigatórias de código e arquitetura estão em [`CLAUDE.md`](CLAUDE.md). Este README é o guia de uso.

## Sumário

1. [Quickstart local (`make dev`)](#quickstart-local-make-dev)
2. [Docker (`docker compose up`)](#docker-docker-compose-up)
3. [Observabilidade (`--profile observability`)](#observabilidade---profile-observability)
4. [Arquitetura](#arquitetura)
5. [Garantias de segurança e consistência](#garantias-de-segurança-e-consistência)
6. [Endpoints](#endpoints-apiv1)
7. [Contrato OpenAPI](#contrato-openapi)
8. [SDKs TypeScript e PHP](#sdks-typescript-e-php)
9. [Carga e caos](#carga-e-caos)
10. [Release check](#release-check)
11. [Production Readiness Gate](#production-readiness-gate)
12. [Comandos](#comandos)
13. [Variáveis de ambiente](#variáveis-de-ambiente)
14. [CI/CD](#cicd)
15. [Estrutura](#estrutura)

## Quickstart local (`make dev`)

Requisitos: PHP ≥ 8.3 (com `pdo_sqlite`; `ffi` para o motor nativo, `pcntl`/`posix` para vários workers), Composer,
Rust 1.85+ (`cargo`), `openssl`, `curl` e `jq`. Node ≥ 22.18 só para o SDK TypeScript.

1. Instale e gere a configuração local (SQLite):

```bash
composer install && cp .env.example .env && php artisan key:generate
```

2. Gere os segredos obrigatórios (chave da cadeia HMAC e segredos de assinatura):

```bash
sed -i "s|^LEDGER_HMAC_KEYS=.*|LEDGER_HMAC_KEYS='{\"1\":\"base64:$(openssl rand -base64 32)\"}'|; s|^API_SIGNING_SECRET=.*|API_SIGNING_SECRET=$(openssl rand -hex 32)|; s|^DEPOSIT_WEBHOOK_SECRET=.*|DEPOSIT_WEBHOOK_SECRET=$(openssl rand -hex 32)|" .env
```

3. Crie o banco e rode as migrations:

```bash
touch database/database.sqlite && php artisan migrate
```

4. Suba a stack (compila os crates Rust; Laravel em `127.0.0.1:8000`, `queue:work` e gateway em `127.0.0.1:8080`;
   Ctrl+C ou a queda de qualquer processo encerra todos):

```bash
make dev
```

5. Em outro terminal, crie duas contas com saldo (depósito pelo ledger) e tokens Sanctum. Os tokens vão só para o
   arquivo (permissão 0600), nunca para o terminal:

```bash
php artisan dev:load-fixtures --users=2 --balance=100000 --output=storage/app/fixtures.json
```

6. Consulte a carteira pela borda:

```bash
TOKEN=$(jq -r '.[0].token' storage/app/fixtures.json) && curl -s http://127.0.0.1:8080/api/v1/wallet -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json'
```

7. Transfira para a segunda conta pela chave (e-mail). O `dev:signed-curl` imprime um `curl` com `X-Timestamp`,
   `X-Signature` e `Idempotency-Key`, válido por 60s:

```bash
TO=$(jq -r '.[1].email' storage/app/fixtures.json) && php artisan dev:signed-curl POST /api/v1/transfers "{\"to_key\":\"$TO\",\"amount_cents\":1500,\"description\":\"Quickstart\"}" --token="$TOKEN" | sh
```

8. Audite saldos e cadeia HMAC:

```bash
make reconcile
```

Os testes rodam em SQLite em memória (`php artisan test`); os de PostgreSQL (particionamento) são pulados ali e rodam com
`DB_CONNECTION=pgsql`. Para gerar uma feature nova nas camadas do projeto: `make feature name=Order/CreateOrder`.

## Docker (`docker compose up`)

O `.env` do host precisa de `APP_KEY`, `DB_PASSWORD`, `LEDGER_HMAC_KEYS` e `API_SIGNING_SECRET` (o compose falha sem elas).

```bash
docker compose up -d --build
```

```bash
docker compose exec app php artisan migrate --force
```

```bash
curl -fsS http://127.0.0.1:8080/up
```

A imagem é multi-stage: `rust:1.85-slim` compila os crates e `dunglas/frankenphp:php8.4` é o runtime, com `pdo_pgsql`,
`ffi`, `redis` e `pcntl`. O `docker/entrypoint.sh` gera `config:cache`, `route:cache` e `event:cache` na partida (dependem
das variáveis do container). O supervisord roda:

| Programa | Processo | `LOG_EXECUTION_CONTEXT` |
|---|---|---|
| `laravel-octane` | `docker/start-http.sh` em `127.0.0.1:8000` (Octane/FrankenPHP → `frankenphp php-server` → `artisan serve`) | `http` |
| `rust-edge-gateway` | `edge_gateway` em `0.0.0.0:8080` → `127.0.0.1:8000` | — |
| `laravel-worker` ×2 | `queue:work` (carteiras, notificações, webhooks) | `queue` |
| `laravel-scheduler` | `schedule:work` (reconciliação 02:00, outbox 1 min, partições mensal) | `scheduler` |

Só a porta 8080 é publicada (`EDGE_PUBLIC_PORT` muda o lado do host); PostgreSQL e Redis (AOF) ficam na rede interna,
com healthchecks e volumes persistentes. Os logs saem em JSON no stderr do container (`docker compose logs -f app`).

## Observabilidade (`--profile observability`)

Prometheus e Grafana ficam fora do boot padrão:

```bash
docker compose --profile observability up -d
```

- **Grafana:** `http://127.0.0.1:3000` (só no host local), com o datasource Prometheus provisionado
  (`docker/observability/grafana/provisioning/`). Defina `GRAFANA_ADMIN_PASSWORD` no `.env`.
- **Prometheus:** `docker/observability/prometheus.yml`, com `network_mode: service:app`, coleta
  `127.0.0.1:8080/edge/metrics` a cada 15s. A porta 9090 fica só na rede interna (o Grafana usa `http://app:9090`).
- **Métricas da borda:** `GET /edge/metrics` no gateway, formato Prometheus, só para conexões de loopback; qualquer
  outra origem recebe 403, e `X-Forwarded-For` não conta. Não passa pelo rate limit nem pelo circuit breaker e não chega
  ao Laravel. Os contadores zeram quando o gateway reinicia.

| Métrica | Tipo | Significado |
|---|---|---|
| `edge_requests_total{code}` | counter | Respostas enviadas ao cliente, da borda ou do upstream, por status (sem contar o próprio `/edge/metrics`). |
| `edge_rate_limited_total` | counter | Requisições recusadas com 429 pelo rate limit (local ou compartilhado). |
| `edge_circuit_breaker_state` | gauge | `0` closed, `1` open, `2` half_open. |
| `edge_upstream_errors_total{kind}` | counter | Falhas do upstream: `connect`, `send`, `timeout`, `invalid_response`, `status_5xx`. |

```bash
docker compose exec app curl -s http://127.0.0.1:8080/edge/metrics
```

- **Logs JSON:** com `LOG_CHANNEL=json_structured` (padrão no compose), cada registro é uma linha JSON em `LOG_JSON_STREAM`
  (padrão stderr) com `message`, `level_name`, `datetime`, `context` e `extra`:

```json
{"message":"...","context":{"trace_id":"4bf92f3577b34da6a3ce929d0e0e4736"},"level":200,"level_name":"INFO","channel":"production","datetime":"...","extra":{"execution":"http","user_id":42}}
```

`trace_id` é o mesmo do `traceparent` e do `X-Trace-Id` devolvido pela borda. `execution` vale `http`, `queue`, `scheduler`
ou `cli`. `user_id` só aparece com usuário autenticado e é só o id: sem e-mail, nome ou token. Comandos de
`Schedule::command()` rodam em subprocesso com saída em `/dev/null`, então o que eles escrevem em stderr não chega ao log
do container.

## Arquitetura

```
                cliente (HTTPS terminado antes, ou direto em :8080)
                   │
                   ▼
┌───────────────────────────────────────────────────────────────────────────┐
│ rust/edge_gateway  (binário std only, :8080: única porta publicada)       │
│  1. parser HTTP estrito (anti request smuggling; Transfer-Encoding → 501) │
│  2. rate limit por IP e por Authorization (local ou Redis) → 429          │
│  3. Idempotency-Key UUID v4/v7 em POST /api/v1/transfers   → 422          │
│     duplicata em voo (credencial + chave)                  → 409          │
│  4. circuit breaker (Closed/Open/Half-Open)                → 503          │
│  5. traceparent W3C, X-Request-Id (UUIDv7), X-Trace-Id, X-Edge-Latency-Us │
│  6. GET /edge/metrics: Prometheus, só via loopback         → 403 fora     │
└───────────────────────────────┬───────────────────────────────────────────┘
                                │ 127.0.0.1:8000 (loopback, traceparent propagado)
                                ▼
┌───────────────────────────────────────────────────────────────────────────┐
│ Laravel 13 (Octane/FrankenPHP → FrankenPHP php-server → artisan serve)    │
│  TraceContextMiddleware (trace_id no log) · SecurityHeadersMiddleware     │
│  VerifyPayloadSignatureMiddleware (X-Signature/X-Timestamp)  → 401        │
│  auth:sanctum · throttle                                                  │
│  FormRequest → DTO → Service → Repository (Eloquent) → Resource           │
│        │                                                                  │
│        │ RustLedgerBridge ──FFI──► rust/ledger_engine (cdylib, std only)  │
│        │   HMAC-SHA256 encadeado por lançamento (fallback PHP idêntico)   │
│        ▼                                                                  │
│  DB::transaction + lockForUpdate (transfers → wallets por user_id ↑)      │
│  ledger + transfer + outbox_webhooks na mesma transação                   │
└──────────┬──────────────────────────────────────────┬─────────────────────┘
           │ escrita: DB_HOST · leitura: DB_READ_HOST  │ filas · cache · locks
           ▼                                          ▼
┌──────────────────────────────────┐      ┌──────────────────────────────────┐
│ PostgreSQL 16                    │      │ Redis 7 (AOF)                    │
│  ledger_entries PARTITION BY     │      │  queue:work ×2                   │
│   RANGE (created_at), mensal     │      │   carteiras, notificações,       │
│  triggers de imutabilidade       │      │   webhooks assinados             │
│  unicidade global de             │      │  schedule:work                   │
│   idempotency_key                │      │   reconciliação 02:00            │
└──────────────────────────────────┘      │   outbox (1 min)                 │
                                          │   partições (mensal)             │
                                          └──────────────────────────────────┘
```

Fluxo de uma transferência (`POST /api/v1/transfers`):

1. **Borda (Rust):** a borda valida o HTTP e aplica o rate limit por IP e por token (429; compartilhado entre instâncias via Redis com `EDGE_REDIS_URL`). Depois exige
   `Idempotency-Key` UUID v4/v7 (422) e barra a duplicata em voo (409). Por fim consulta o circuit breaker (503 sem tocar
   no PHP). Gera `X-Request-Id`, reescreve o `traceparent` e repassa ao Laravel.
2. **Laravel:** `TraceContextMiddleware` compartilha o `trace_id` nos logs. `VerifyPayloadSignatureMiddleware` confere
   `X-Signature`/`X-Timestamp` (401). Depois vêm `auth:sanctum` e `throttle`.
3. **Camadas:** `TransferFundsRequest` higieniza e valida, `toDto()` cria o DTO e `TransferFundsService` abre a
   transação. Repositórios Eloquent tratam a persistência e o Resource whitelista a resposta.
4. **Transação:** trava `transfers` e depois `wallets` em ordem crescente de `user_id`. Grava o par DEBIT/CREDIT com
   `entry_hash` encadeado (via `RustLedgerBridge` → `libledger_engine.so`, ou fallback PHP byte-idêntico), o registro em
   `transfers` e a mensagem do outbox, tudo no mesmo commit.
5. **Assíncrono:** `finance:process-outbox` entrega o webhook assinado com backoff. A reconciliação diária reverifica
   saldos e cadeia.

| Componente | Local | Papel |
|---|---|---|
| Edge Gateway | `rust/edge_gateway/` | Reverse proxy std only: rate limit, idempotência em voo, circuit breaker, tracing W3C, Request-ID e `/edge/metrics`. |
| Motor do ledger | `rust/ledger_engine/` | `cdylib` (ABI 2) com `compute_entry_hash` e `verify_ledger_batch`, chamado via FFI. |
| API | `app/Http/` | Controllers finos, FormRequests, Resources e middlewares de trace, assinatura e cabeçalhos de segurança. |
| Domínio | `app/Services/`, `app/DTOs/`, `app/Repositories/` | Regras de negócio, transações e locks, e queries Eloquent atrás de interfaces. |
| Assíncrono | `app/Jobs/`, `app/Listeners/`, `routes/console.php` | Criação de carteira, outbox de webhooks, reconciliação e partições. |
| Observabilidade | `app/Logging/Ops/`, `docker/observability/` | Logs JSON (`trace_id`, `execution`, `user_id`), Prometheus e Grafana. |
| SDKs | `sdk/php/`, `sdk/typescript/` | Clientes tipados que assinam e geram `Idempotency-Key`/`traceparent`. |

## Garantias de segurança e consistência

| Garantia | Como |
|---|---|
| Ledger imutável | Eloquent lança `LogicException` em update/delete. No PostgreSQL, triggers `BEFORE UPDATE/DELETE` no pai valem para todas as partições, e há trigger `BEFORE TRUNCATE` no pai e em cada partição. |
| Evidência de adulteração | `entry_hash` = HMAC-SHA256 encadeado ao lançamento anterior, com chave versionada (`LEDGER_HMAC_KEYS`). A ponta da cadeia fica ancorada em `wallets.last_entry_hash`. A reconciliação diária reverifica tudo. |
| Sem saldo negativo nem deadlock | Carteiras travadas com `lockForUpdate`, sempre em ordem crescente de `user_id`. |
| Idempotência | `Idempotency-Key` obrigatória: o gateway faz um filtro rápido e o Laravel é a fonte da verdade. No PostgreSQL a unicidade global é garantida pela tabela `ledger_entry_idempotency_keys`, alimentada por trigger. |
| Anti-tampering e anti-replay | `X-Signature` = `hash_hmac('sha256', "{X-Timestamp}.{MÉTODO}.{path}.{corpo bruto}", API_SIGNING_SECRET)`, comparada com `hash_equals`. A diferença de relógio aceita é de ±60s. |
| Anti-IDOR | Rotas de consulta sem id de carteira, sempre com escopo no usuário autenticado. Estorno só pelo remetente. |
| Anti-enumeração | Transferência por chave (e-mail/telefone): chave inexistente, ambígua ou sem carteira devolve o mesmo 422, e a resposta não traz o id interno do destinatário. |
| Cash-in autêntico | O webhook de depósito exige assinatura com `DEPOSIT_WEBHOOK_SECRET`, distinto do segredo dos clientes; é idempotente por `external_transaction_id`. |
| Saque sem gasto duplo | O saque debita na mesma transação que valida o saldo (carteira travada), antes de o pagamento externo ser processado. |
| Entrega confiável de eventos | Transactional outbox. Webhooks assinados (`X-Webhook-Signature`), com backoff exponencial e dead letter após 5 tentativas. |
| Proteção do PHP | Rate limit, validação de formato e circuit breaker na borda, antes de acordar o PHP. |
| Rastreabilidade | O trace-id do `traceparent` aparece em `X-Trace-Id` e no contexto de todo log do Laravel. |
| Segredos | `.env` fora do git e da imagem (`.dockerignore`). O compose falha sem as variáveis obrigatórias. |

## Endpoints (`/api/v1`)

| Método e rota | Proteções | Descrição |
|---|---|---|
| `POST /users` | `throttle:10,1` | Cadastro (`name`, `email`, `password`, `password_confirmation`, `phone?`). A carteira BRL é criada pela fila. |
| `POST /transfers` | assinatura, `auth:sanctum`, `throttle:30,1`, `Idempotency-Key` | Transferência (`to_user_id` ou `to_key`, `amount_cents`, `description`). `to_key` é e-mail ou telefone do destinatário (normalizado; a resposta mostra a chave, não o id). Chave inexistente, ambígua ou sem carteira → 422 genérico. Responde 201; uma repetição devolve 200. |
| `POST /transfers/scheduled` | assinatura, `auth:sanctum`, `throttle:20,1,scheduled` | Agenda (`to_user_id`, `amount_cents`, `recurrence` `once`/`weekly`/`monthly`, `next_run_at` futuro). 201. Saldo e limites são verificados na execução (`finance:process-scheduled`). |
| `GET /transfers/scheduled?cursor=` | `auth:sanctum`, `throttle:60,1,scheduled-list` | Agendamentos do usuário, 25 por página (`meta.next_cursor`). |
| `DELETE /transfers/scheduled/{id}` | assinatura, `auth:sanctum`, `throttle:20,1,scheduled` | Cancela (só o dono; outro usuário → 403, concluído → 409). |
| `POST /transfers/{referenceId}/refund` | assinatura, `auth:sanctum`, `throttle:20,1`, `Idempotency-Key` | Estorno pelo remetente (409 se o status não permitir). |
| `POST /webhooks/deposits` | assinatura com `DEPOSIT_WEBHOOK_SECRET` | Cash-in do provedor (`external_transaction_id`, `user_id`, `amount_cents`, `currency`), creditado na carteira dessa moeda (sem ela → 422). Idempotente por `external_transaction_id`: repetição devolve 200, mesmo id com outros dados 409. Gera `deposit.completed`. |
| `POST /withdrawals` | assinatura, `auth:sanctum`, `throttle:20,1,withdrawal`, `Idempotency-Key` | Saque (`amount_cents`, `destination`). Debita na hora (bloqueio preventivo), 422 sem saldo. Gera `withdrawal.requested`. |
| `POST /wallets` | `auth:sanctum`, `throttle:10,1,wallets` | Abre carteira em `BRL`, `USD` ou `EUR` (`currency`), uma por moeda: 201 nova, 200 se já existir. |
| `POST /wallets/exchange` | assinatura, `auth:sanctum`, `throttle:20,1,exchange`, `Idempotency-Key` | Câmbio entre carteiras do usuário (`from_currency`, `to_currency`, `amount_cents`, `rate_micros` = taxa × 1.000.000). `converted_cents` = ⌊valor × taxa⌋ em bcmath, sem float. DEBIT + CREDIT com o mesmo `reference_id`; mesma moeda, carteira ausente, saldo insuficiente ou conversão < 1 centavo → 422. Gera `wallet.exchanged`. |
| `GET /wallet` | `auth:sanctum`, `throttle:60,1,wallet` | `balance_cents` e `currency` da carteira principal do usuário (a do cadastro), somando os shards se houver. |
| `GET /wallet/entries?type=credit\|debit&cursor=` | `auth:sanctum`, `throttle:60,1,wallet` | Extrato do mais recente para o mais antigo, 25 por página (`meta.next_cursor`). |
| `PUT /wallet/limits` | assinatura, `auth:sanctum`, `throttle:10,1,limits` | Limites (`daily_limit_cents`, `nightly_limit_cents` 20h–6h, `single_tx_limit_cents`). Redução vale na hora; aumento fica em `pending` por 24h. Transferências e saques acima de um limite → 422; ≥ 3 débitos iguais (valor e destino) em 5 min → 429. |
| `POST /ops/wallets/{walletId}/shard` | `auth:sanctum`, auditoria, administrador (`users.is_admin`), `throttle:10,1,ops-shard` | Divide uma hot-wallet em `shards` sub-carteiras (padrão 8, máx. 64; 201 criou, 200 já existiam; 403 sem papel de administrador). Transferências e depósitos para ela passam a creditar um shard sorteado (`random_int`), distribuindo a contenção de linha. |
| `GET /ops/health` | `auth:sanctum`, auditoria, `throttle:60,1,ops` | Motor do ledger (`rust_ffi_loaded`, `engine`), versão da chave HMAC ativa, outbox `pending`/`failed` e conexões de escrita/leitura do banco. 503 se degradado (banco inacessível ou chave ativa ausente). |
| `GET /docs/openapi.yaml` | público fora de produção; `auth:sanctum` em produção | Contrato OpenAPI 3.1 (`docs/openapi.yaml`). |
| `GET /up` | — | Healthcheck público. |

Tokens Sanctum não são emitidos pela API; crie-os fora dela, por exemplo `$user->createToken('app')->plainTextToken` no `php artisan tinker`.

Exemplo de requisição assinada:

```bash
TS=$(date +%s); BODY='{"to_user_id":2,"amount_cents":1500,"description":"Aluguel"}'
SIG=$(printf '%s' "$TS.POST./api/v1/transfers.$BODY" | openssl dgst -sha256 -hmac "$API_SIGNING_SECRET" | awk '{print $2}')
curl -X POST http://127.0.0.1:8080/api/v1/transfers \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -H "Idempotency-Key: $(uuidgen)" -H "X-Timestamp: $TS" -H "X-Signature: $SIG" -d "$BODY"
```

## Contrato OpenAPI

`docs/openapi.yaml` (OpenAPI 3.1) descreve todas as rotas, os headers de segurança (`Authorization`, `Idempotency-Key`,
`X-Timestamp`, `X-Signature`, `traceparent`), os headers de resposta (`X-Trace-Id`, `X-Request-Id`, `Retry-After`) e os
schemas de requisição, resposta e erro. É servido em `GET /api/v1/docs/openapi.yaml`. O teste `OpenApiDocsTest` falha se
uma rota da API não estiver documentada, e o CI valida o arquivo com `openapi-spec-validator`. Para validar localmente:

```bash
python3 -m pip install openapi-spec-validator && python3 -m openapi_spec_validator docs/openapi.yaml
```

## SDKs TypeScript e PHP

Os dois clientes seguem `docs/openapi.yaml`. Em cada escrita geram `Idempotency-Key` (UUIDv4, ou a informada para
reenvio), `X-Timestamp`, `X-Signature` e `traceparent` W3C. O corpo JSON é serializado uma vez e enviado exatamente
como assinado. Uso **só no servidor**: o segredo de assinatura não pode ir para o cliente final.

| | PHP (`sdk/php/`) | TypeScript (`sdk/typescript/`) |
|---|---|---|
| Runtime | PHP ^8.4 (roda em 8.3), `Illuminate\Http\Client\Factory` | Node ≥ 22.18, zero dependências (`fetch` + Web Crypto) |
| Métodos | `getWallet`, `listEntries`, `transfer`, `refundTransfer`, `requestWithdrawal`, `createWallet`, `exchangeCurrency`, `updateLimits`, `scheduleTransfer`, `listScheduledTransfers`, `cancelScheduledTransfer`, `shardWallet`, `getOpsHealth` | os mesmos |
| Escrita | `WriteResult<T>`: `data`, `replayed` (HTTP 200), `idempotencyKey`, `traceId` | idem |
| Erros | `AuthenticationException` (401), `ConflictException` (409), `ValidationException` (422, `errors`), `RateLimitException` (429, `retryAfter`), `ServiceUnavailableException` (503, `retryAfter`), `TransportException` (rede), `UnexpectedResponseException` | `AuthenticationError`, `ConflictError`, `ValidationError`, `RateLimitError`, `ServiceUnavailableError`, `TransportError`, `UnexpectedResponseError`, todos `LedgerEdgeError` |
| Testes | `php artisan test --filter=Sdk` | `cd sdk/typescript && node --test 'test/*.test.ts'` |

PHP (namespace `FastLaravel\LedgerSdk\`, autoload em `autoload-dev` da raiz):

```php
use FastLaravel\LedgerSdk\Exceptions\RateLimitException;
use FastLaravel\LedgerSdk\LedgerEdgeClient;
use FastLaravel\LedgerSdk\Models\TransferInput;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Str;

$client = new LedgerEdgeClient(new Factory, 'http://127.0.0.1:8080', $token, $apiSigningSecret, timeoutSeconds: 10.0);
$input = TransferInput::toKey('bia@example.com', 1500, 'Aluguel');
$key = (string) Str::uuid(); // fixada para o reenvio ser idempotente

try {
    $result = $client->transfer($input, $key);
} catch (RateLimitException $e) {
    sleep($e->retryAfter ?? 1);
    $result = $client->transfer($input, $key); // mesma chave: no máximo uma transferência
}
echo $result->data->referenceId, $result->replayed ? ' (reenvio)' : '';
```

TypeScript (importa o `.ts` direto; `typescript`/`@types/node` são opcionais, só para `tsc --noEmit` após `npm ci`):

```ts
import { LedgerEdgeClient, RateLimitError } from './sdk/typescript/src/client.ts';

const client = new LedgerEdgeClient({ baseUrl: 'http://127.0.0.1:8080', token, signingSecret, timeoutMs: 10_000 });
const input = { to_key: 'bia@example.com', amount_cents: 1500, description: 'Aluguel' };
const idempotencyKey = crypto.randomUUID(); // fixada para o reenvio ser idempotente

let result;
try {
    result = await client.transfer(input, { idempotencyKey });
} catch (error) {
    if (!(error instanceof RateLimitError)) throw error;
    await new Promise((resolve) => setTimeout(resolve, (error.retryAfter ?? 1) * 1000));
    result = await client.transfer(input, { idempotencyKey });
}
console.log(result.data.reference_id, result.replayed);
```

`sdk/test-vectors/signature.json`, calculado fora dos SDKs (Python `hmac`), garante que as duas assinaturas batem byte a
byte com o `VerifyPayloadSignatureMiddleware`. `tests/Feature/Sdk/LedgerEdgeClientTest.php` exercita o cliente PHP pelo
kernel real (rotas, middleware, Sanctum e banco).

## Carga e caos

`make load-test` (`scripts/load-smoke.sh`) usa só `curl`, `openssl`, `jq` e `php` contra a stack já no ar (`make dev`).
Exit 1 em qualquer falha:

| Fase | O que verifica |
|---|---|
| Contas | `dev:load-fixtures`: usuários, carteira e saldo via depósito (ledger), tokens com expiração em JSON 0600. |
| Leituras | Rajada de `GET /api/v1/wallet`. |
| Transferências | Concorrentes e assinadas por id, e-mail e telefone (201, 422 só por saldo, 429 tolerado). |
| Idempotência | A mesma `Idempotency-Key` ×10 em paralelo: um único 201 e um único `reference_id`. |
| Borda | Gateway próprio (`LOAD_EDGE_PORT`, 18081): chave inválida → 422, flood → 429 com `Retry-After`, p95 < 50ms. |
| Caos | Gateway (`LOAD_CHAOS_GATEWAY_PORT`, 18082) diante de `tests/load/chaos-upstream.php`: Closed → 500 ×3 → Open (503, upstream intocado) → Half-Open (uma sonda) → Closed. |
| k6 | Se instalado: `tests/load/k6_financial_stress.js` e `tests/load/k6_chaos_breaker.js` (instruções no topo de cada um). |
| Consistência | Soma dos saldos conservada e `finance:reconcile-wallets --sync` sem divergência. |

Para concorrência real no Laravel, use PostgreSQL (um `.env.<APP_ENV>` fora do git, com `APP_ENV=<env>` nos dois lados),
vários workers e o rate limit do gateway principal afrouxado:

```bash
PHP_CLI_SERVER_WORKERS=8 php artisan serve --port=8000
```

```bash
EDGE_RATE_BURST=500 EDGE_RATE_PER_SEC=200 rust/edge_gateway/target/release/edge_gateway
```

```bash
make load-test
```

## Release check

```bash
make release-check
```

`scripts/release-check.sh` roda as etapas em sequência, sem parar na primeira falha. No fim imprime um relatório e sai
com exit 1 se alguma etapa falhar:

| Etapa | O que faz |
|---|---|
| 1. Lint | `make lint-all`: Clippy `-D warnings`, Pint `--test`, PHPStan nível 8 e `tsc --noEmit` (se instalado). |
| 2. Testes | `make test-all`: Rust (unitários e integração dos dois crates), PHPUnit e SDK TS. |
| 3. Segurança | Em `git ls-files`: nenhum `.env` além do `.env.example`, nenhuma chave privada (cabeçalho PEM/OpenSSH no conteúdo ou nome `*.pem`, `*.key`, `id_rsa`…), nenhum binário (`.so`, `.dylib`, `.dll`, `.a`, `.o` ou cabeçalho ELF/Mach-O/PE). |
| 4a. `docker-compose.yml` | `docker compose config` no boot padrão e com `--profile observability`, com valores fictícios para as variáveis obrigatórias. Sem Docker, usa PyYAML. |
| 4b. `docker/supervisord.conf` | Sintaxe INI, `command` em todo `[program:*]`, caminhos do repositório existentes e `environment` bem formado. |
| 4c. `docs/openapi.yaml` | `openapi-spec-validator`. Sem ele, só YAML + `openapi: 3.1` + `paths`. |

Uma etapa cuja ferramenta falta aparece como `PULADA`, com o motivo, e não reprova. Nada é baixado.

## Production Readiness Gate

```bash
make production-audit
```

```bash
AUDIT_DB_HOST=127.0.0.1 AUDIT_DB_DATABASE=fl_audit AUDIT_DB_USERNAME=fl AUDIT_DB_PASSWORD=fl make production-audit
```

O script sobe uma stack própria nas portas 8080/8000 (pare o `make dev` antes). Sem `AUDIT_DB_HOST`, usa um SQLite
temporário. Com ele, usa o PostgreSQL indicado, e **esse banco é apagado**: use um banco descartável. Exit 1 em qualquer
falha, com um relatório numérico no fim:

| Fase | O que prova |
|---|---|
| Red Team (`tests/Feature/Security/RedTeamSecurityAuditTest.php`) + suíte completa | Replay após 61s, bit-flipping e IDOR/enumeração bloqueados; `UPDATE`/`DELETE`/`TRUNCATE` direto barrados pelas triggers; saldo ou hash adulterado detectado pela reconciliação. |
| Hot-wallet | 100 transferências assinadas e simultâneas para uma única carteira: p50/p95/p99, 100 × 201, saldo exato e `finance:reconcile-wallets --sync` com 0 centavos de divergência e 0 violações HMAC. |
| Caos | Laravel derrubado sob tráfego: 503 com `Retry-After` da borda em milissegundos, upstream poupado (só as sondas do Half-Open), recuperação automática para 200 ao religar e nova reconciliação limpa. |

## Comandos

| `make` | O que faz |
|---|---|
| `make help` | Lista os alvos. |
| `make build-rust` | `cargo build --release` do `ledger_engine` (`.so` do FFI) e do `edge_gateway`. |
| `make lint-all` | Clippy `-D warnings` nos dois crates, `pint --test`, PHPStan nível 8 (`app/` + `sdk/php/src/`) e `tsc --noEmit` do SDK TS, se instalado. |
| `make test-all` | Compila os crates e roda `cargo test` nos dois, `php artisan test` e `node --test` do SDK TS. |
| `make release-check` | Auditoria de release (`scripts/release-check.sh`, seção acima). |
| `make production-audit` | Gate de produção: Red Team, hot-wallet e caos (`scripts/production-audit.sh`, seção acima). |
| `make dev` | Laravel, `queue:work` e gateway locais (SQLite). Ctrl+C encerra todos. |
| `make reconcile` | `finance:reconcile-wallets --sync`: saldos e cadeia HMAC (exit 1 se divergir). |
| `make prod-up` | Compila, gera caches e sobe o `docker/supervisord.conf`. |
| `make feature name=Order/CreateOrder` | Gera Request, DTO, Service, Resource e teste da feature (`make:domain-feature`). |
| `make load-test` | Smoke de carga e caos contra a stack no ar (`scripts/load-smoke.sh`, abaixo). |
| `make signed-curl method=POST path=/api/v1/transfers payload='{...}' token=...` | Imprime um `curl` assinado, válido por 60s (`dev:signed-curl`). |

| Artisan | Agenda | O que faz |
|---|---|---|
| `finance:reconcile-wallets [--sync]` | diário, 02:00 | Compara saldo e ledger e reverifica a cadeia HMAC. |
| `finance:process-outbox [--limit=100]` | a cada minuto | Enfileira os webhooks pendentes vencidos. |
| `finance:process-scheduled [--batch=50]` | a cada minuto | Executa as transferências agendadas vencidas (`FOR UPDATE SKIP LOCKED` no PostgreSQL, Idempotency-Key UUIDv5 por ocorrência). |
| `finance:ensure-ledger-partitions [--months=2]` | mensal, dia 1, 03:00 | Cria as partições do mês atual e dos próximos. No SQLite não faz nada. |

## Variáveis de ambiente

As genéricas do Laravel (`APP_*`, `DB_*`, `REDIS_*`, `QUEUE_CONNECTION` etc.) estão no `.env.example`. As específicas do projeto:

| Variável | Padrão | Uso |
|---|---|---|
| `LEDGER_HMAC_KEYS` | obrigatória | JSON `{"versão":"chave"}` (aceita `base64:`) das chaves da cadeia HMAC. |
| `LEDGER_HMAC_CURRENT_VERSION` | `1` | Versão usada nos novos lançamentos. Nunca diminui. |
| `LEDGER_ENGINE_NATIVE` | `true` | Usa o motor Rust via FFI quando disponível. |
| `LEDGER_ENGINE_PATH` | `rust/ledger_engine/target/release/libledger_engine.so` | Caminho da biblioteca nativa. |
| `API_SIGNING_SECRET` | obrigatória | Segredo do `X-Signature` (HMAC) nas rotas financeiras de escrita. Vazio recusa o HMAC com 401. Parceiros com `X-Client-Id` assinam com Ed25519 (chave pública em `api_clients`) e não dependem dele. |
| `DEPOSIT_WEBHOOK_SECRET` | vazio | Segredo do `X-Signature` do webhook de depósito (só o provedor de pagamentos o conhece). Vazio recusa depósitos com 401. |
| `WEBHOOK_TARGET_URL` / `WEBHOOK_SIGNING_SECRET` | vazio | Destino e segredo dos webhooks. Sem eles, nada é enviado. |
| `WEBHOOK_TIMEOUT` | `10` | Timeout, em segundos, da entrega de webhook. |
| `LIMITS_TIMEZONE` | `America/Sao_Paulo` | Fuso dos limites diário e noturno (20h–6h). |
| `DB_READ_HOST` | `DB_HOST` | Réplica de leitura do PostgreSQL (`sticky`). |
| `EDGE_LISTEN` / `EDGE_UPSTREAM` | `127.0.0.1:8080` / `127.0.0.1:8000` | Endereços do gateway. |
| `EDGE_RATE_BURST` / `EDGE_RATE_PER_SEC` | `100` / `50` (compose) | Token bucket por IP e por credencial. |
| `EDGE_REDIS_URL` | vazio | `redis://[[usuário]:senha@]host[:porta][/db]`: rate limit compartilhado entre instâncias (janela deslizante `edge:rl:{ip}:{janela}`). Vazio ou Redis fora → memória local. |
| `EDGE_REDIS_TIMEOUT_MS` / `EDGE_REDIS_RETRY_MS` | `50` / `1000` | Timeout de cada operação no Redis e tempo em memória local após uma falha. |
| `EDGE_RATE_WINDOW_MS` | `burst / rate_per_sec` (mín. 1s) | Janela do rate limit compartilhado. |
| `EDGE_CB_FAILURE_THRESHOLD` | `5` | Falhas consecutivas que abrem o circuito. |
| `EDGE_CB_FAILURE_RATE` / `EDGE_CB_MIN_REQUESTS` | `0.5` / `10` | Taxa de falha que abre o circuito, válida a partir do mínimo de requisições na janela. |
| `EDGE_CB_WINDOW_MS` / `EDGE_CB_OPEN_MS` | `10000` / `15000` | Janela deslizante e tempo com o circuito aberto. |
| `EDGE_PUBLIC_PORT` | `8080` | Porta publicada no host (compose). |
| `LOG_CHANNEL` | `stack` (`json_structured` no compose) | `json_structured`: uma linha JSON por registro, com `context.trace_id`, `extra.execution` e `extra.user_id`. |
| `LOG_JSON_STREAM` | `php://stderr` | Destino do canal `json_structured` (stream ou arquivo). |
| `LOG_EXECUTION_CONTEXT` | detectado | Força `extra.execution` (`http`, `queue`, `scheduler`, `cli`). O supervisord define por processo. |
| `GRAFANA_PORT` / `GRAFANA_ADMIN_USER` / `GRAFANA_ADMIN_PASSWORD` | `3000` / `admin` / `admin` | Grafana do profile `observability`, publicado só em `127.0.0.1`. |
| `PROMETHEUS_RETENTION` | `15d` | Retenção do TSDB do Prometheus. |

## CI/CD

`.github/workflows/ci.yml` roda em push para `main`/`claude/**` e em pull requests:

| Job | O que faz |
|---|---|
| `rust` (matriz `ledger_engine`, `edge_gateway`) | Toolchain 1.85 (a mesma do Dockerfile), cache do Cargo, `cargo clippy --locked --all-targets -- -D warnings` e `cargo test --locked`. |
| `laravel` | PHP 8.4 (`pdo_pgsql`, `ffi`, `pcntl`, `mbstring`, `bcmath`) com service `postgres:16-alpine`. Compila o `ledger_engine`, instala o Composer, valida o OpenAPI, roda Pint, PHPStan e `php artisan test --fail-on-skipped` contra o PostgreSQL e, no fim, `finance:reconcile-wallets --sync` exigindo `motor: rust-ffi`. |

## Estrutura

```
app/            Laravel por camada e domínio (Finance, User, Ops): Http, DTOs, Services, Repositories, Jobs, Logging…
docs/           openapi.yaml (contrato OpenAPI 3.1)
sdk/            clientes PHP e TypeScript + vetores de assinatura
.github/        workflow de CI
rust/edge_gateway/   reverse proxy de borda (std only)
rust/ledger_engine/  cdylib do HMAC encadeado (FFI, ABI 2)
docker/         entrypoint, start-http.sh, supervisord.conf e observability/ (Prometheus, Grafana)
stubs/          tipos do FFI para o PHPStan
tests/          Feature (HTTP, filas, PostgreSQL), Unit e load/ (k6 + upstream de caos)
scripts/        dev.sh, load-smoke.sh, release-check.sh e production-audit.sh
```
