# FastLaravel-FrameWork

Carteira digital com ledger financeiro imutável. A arquitetura é híbrida:

- um **gateway de borda em Rust** protege o PHP;
- o **Laravel 13** concentra a regra de negócio;
- um **motor criptográfico em Rust** é chamado via FFI.

A persistência fica no **PostgreSQL 16** (ledger particionado por mês) e no **Redis 7**.

As regras obrigatórias de código e arquitetura estão em [`CLAUDE.md`](CLAUDE.md). Este README é a visão geral técnica.

## Arquitetura

```
                cliente (HTTPS terminado antes, ou direto em :8080)
                   │
                   ▼
┌───────────────────────────────────────────────────────────────────────────┐
│ rust/edge_gateway  (binário std only, :8080: única porta publicada)       │
│  1. parser HTTP estrito (anti request smuggling; Transfer-Encoding → 501) │
│  2. token bucket por IP e por Authorization                → 429          │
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
| `POST /transfers/{referenceId}/refund` | assinatura, `auth:sanctum`, `throttle:20,1`, `Idempotency-Key` | Estorno pelo remetente (409 se o status não permitir). |
| `POST /webhooks/deposits` | assinatura com `DEPOSIT_WEBHOOK_SECRET` | Cash-in do provedor (`external_transaction_id`, `user_id`, `amount_cents`, `currency`). Idempotente por `external_transaction_id`: repetição devolve 200, mesmo id com outros dados 409. Gera `deposit.completed`. |
| `POST /withdrawals` | assinatura, `auth:sanctum`, `throttle:20,1,withdrawal`, `Idempotency-Key` | Saque (`amount_cents`, `destination`). Debita na hora (bloqueio preventivo), 422 sem saldo. Gera `withdrawal.requested`. |
| `GET /wallet` | `auth:sanctum`, `throttle:60,1,wallet` | `balance_cents` e `currency` da carteira do usuário. |
| `GET /wallet/entries?type=credit\|debit&cursor=` | `auth:sanctum`, `throttle:60,1,wallet` | Extrato do mais recente para o mais antigo, 25 por página (`meta.next_cursor`). |
| `GET /ops/health` | `auth:sanctum`, `throttle:60,1,ops` | Motor do ledger (`rust_ffi_loaded`, `engine`), versão da chave HMAC ativa, outbox `pending`/`failed` e conexões de escrita/leitura do banco. 503 se degradado (banco inacessível ou chave ativa ausente). |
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

## SDKs

Clientes tipados que assinam, geram `Idempotency-Key` e propagam `traceparent` sozinhos (uso no servidor):

```php
$client = new FastLaravel\LedgerSdk\LedgerEdgeClient(new Illuminate\Http\Client\Factory, 'http://127.0.0.1:8080', $token, $apiSigningSecret);
$result = $client->transfer(FastLaravel\LedgerSdk\Models\TransferInput::toKey('bia@example.com', 1500, 'Aluguel'));
```

```ts
import { LedgerEdgeClient } from './sdk/typescript/src/client.ts';
const client = new LedgerEdgeClient({ baseUrl: 'http://127.0.0.1:8080', token, signingSecret });
const { data, replayed } = await client.transfer({ to_key: 'bia@example.com', amount_cents: 1500, description: 'Aluguel' });
```

`sdk/php/` (PHP ^8.4, `Illuminate\Http\Client`) e `sdk/typescript/` (zero dependências: `fetch` + Web Crypto, Node ≥ 22.18)
expõem `getWallet`, `listEntries`, `transfer`, `refundTransfer`, `requestWithdrawal` e `getOpsHealth`, com erros tipados
para 401, 409, 422, 429 e 503. Os vetores de `sdk/test-vectors/signature.json` garantem que as duas assinaturas batem
byte a byte com o `VerifyPayloadSignatureMiddleware`.

## Variáveis de ambiente

As genéricas do Laravel (`APP_*`, `DB_*`, `REDIS_*`, `QUEUE_CONNECTION` etc.) estão no `.env.example`. As específicas do projeto:

| Variável | Padrão | Uso |
|---|---|---|
| `LEDGER_HMAC_KEYS` | obrigatória | JSON `{"versão":"chave"}` (aceita `base64:`) das chaves da cadeia HMAC. |
| `LEDGER_HMAC_CURRENT_VERSION` | `1` | Versão usada nos novos lançamentos. Nunca diminui. |
| `LEDGER_ENGINE_NATIVE` | `true` | Usa o motor Rust via FFI quando disponível. |
| `LEDGER_ENGINE_PATH` | `rust/ledger_engine/target/release/libledger_engine.so` | Caminho da biblioteca nativa. |
| `API_SIGNING_SECRET` | obrigatória | Segredo do `X-Signature` nas rotas financeiras de escrita. Vazio recusa tudo com 401. |
| `DEPOSIT_WEBHOOK_SECRET` | vazio | Segredo do `X-Signature` do webhook de depósito (só o provedor de pagamentos o conhece). Vazio recusa depósitos com 401. |
| `WEBHOOK_TARGET_URL` / `WEBHOOK_SIGNING_SECRET` | vazio | Destino e segredo dos webhooks. Sem eles, nada é enviado. |
| `WEBHOOK_TIMEOUT` | `10` | Timeout, em segundos, da entrega de webhook. |
| `DB_READ_HOST` | `DB_HOST` | Réplica de leitura do PostgreSQL (`sticky`). |
| `EDGE_LISTEN` / `EDGE_UPSTREAM` | `127.0.0.1:8080` / `127.0.0.1:8000` | Endereços do gateway. |
| `EDGE_RATE_BURST` / `EDGE_RATE_PER_SEC` | `100` / `50` (compose) | Token bucket por IP e por credencial. |
| `EDGE_CB_FAILURE_THRESHOLD` | `5` | Falhas consecutivas que abrem o circuito. |
| `EDGE_CB_FAILURE_RATE` / `EDGE_CB_MIN_REQUESTS` | `0.5` / `10` | Taxa de falha que abre o circuito, válida a partir do mínimo de requisições na janela. |
| `EDGE_CB_WINDOW_MS` / `EDGE_CB_OPEN_MS` | `10000` / `15000` | Janela deslizante e tempo com o circuito aberto. |
| `EDGE_PUBLIC_PORT` | `8080` | Porta publicada no host (compose). |
| `LOG_CHANNEL` | `stack` (`json_structured` no compose) | `json_structured`: uma linha JSON por registro, com `context.trace_id`, `extra.execution` e `extra.user_id`. |
| `LOG_JSON_STREAM` | `php://stderr` | Destino do canal `json_structured` (stream ou arquivo). |
| `LOG_EXECUTION_CONTEXT` | detectado | Força `extra.execution` (`http`, `queue`, `scheduler`, `cli`). O supervisord define por processo. |
| `GRAFANA_PORT` / `GRAFANA_ADMIN_USER` / `GRAFANA_ADMIN_PASSWORD` | `3000` / `admin` / `admin` | Grafana do profile `observability`, publicado só em `127.0.0.1`. |
| `PROMETHEUS_RETENTION` | `15d` | Retenção do TSDB do Prometheus. |

## Comandos

| `make` | O que faz |
|---|---|
| `make help` | Lista os alvos. |
| `make build-rust` | `cargo build --release` do `ledger_engine` (`.so` do FFI) e do `edge_gateway`. |
| `make lint-all` | Clippy `-D warnings` nos dois crates, `pint --test` e PHPStan nível 8. |
| `make test-all` | Compila os crates e roda `cargo test` nos dois e `php artisan test`. |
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
| `finance:ensure-ledger-partitions [--months=2]` | mensal, dia 1, 03:00 | Cria as partições do mês atual e dos próximos. No SQLite não faz nada. |

## Carga e caos

`make load-test` (`scripts/load-smoke.sh`) usa só `curl`, `openssl`, `jq` e `php` contra a stack já no ar
(`make dev`): cria contas com saldo via depósito (`php artisan dev:load-fixtures`), dispara leituras e transferências
concorrentes assinadas (inclusive a mesma `Idempotency-Key` em paralelo), mede o bloqueio da borda (422/429,
p95 < 50ms), força o circuit breaker por Closed → Open → Half-Open → Closed com um upstream de caos e termina
conferindo a soma dos saldos e `finance:reconcile-wallets --sync`. Com o [k6](https://k6.io) instalado, também roda
`tests/load/k6_financial_stress.js` e `tests/load/k6_chaos_breaker.js` (instruções no topo de cada arquivo).

Para concorrência real no Laravel, suba com PostgreSQL e vários workers, e afrouxe o rate limit do gateway principal:

```bash
PHP_CLI_SERVER_WORKERS=8 php artisan serve --port=8000
```

```bash
EDGE_RATE_BURST=500 EDGE_RATE_PER_SEC=200 rust/edge_gateway/target/release/edge_gateway
```

```bash
make load-test
```

## CI/CD

`.github/workflows/ci.yml` roda em push para `main`/`claude/**` e em pull requests:

| Job | O que faz |
|---|---|
| `rust` (matriz `ledger_engine`, `edge_gateway`) | Toolchain 1.85 (a mesma do Dockerfile), cache do Cargo, `cargo clippy --locked --all-targets -- -D warnings` e `cargo test --locked`. |
| `laravel` | PHP 8.4 (`pdo_pgsql`, `ffi`, `pcntl`, `mbstring`, `bcmath`) com service `postgres:16-alpine`. Compila o `ledger_engine`, instala o Composer, valida o OpenAPI, roda Pint, PHPStan e `php artisan test --fail-on-skipped` contra o PostgreSQL e, no fim, `finance:reconcile-wallets --sync` exigindo `motor: rust-ffi`. |

## Desenvolvimento

```bash
composer install && cp .env.example .env && php artisan key:generate
```

```bash
php artisan migrate
```

```bash
make dev
```

O desenvolvimento usa SQLite e `artisan serve`, com o gateway em `127.0.0.1:8080`. Os testes rodam em SQLite em memória; os testes exclusivos de PostgreSQL (particionamento) são pulados ali e rodam quando `DB_CONNECTION=pgsql`.

## Produção (Docker)

O `.env` do host precisa de `APP_KEY`, `DB_PASSWORD`, `LEDGER_HMAC_KEYS` e `API_SIGNING_SECRET`.

```bash
docker compose up -d --build
```

```bash
docker compose exec app php artisan migrate --force
```

A imagem é multi-stage: `rust:1.85-slim` compila os crates e `dunglas/frankenphp:php8.4` é o runtime, com `pdo_pgsql`, `ffi`, `redis` e `pcntl`. O supervisord roda o HTTP na porta 8000, o gateway na 8080, dois workers e o scheduler. Só a porta 8080 é publicada; PostgreSQL e Redis ficam na rede interna, com healthchecks e volumes persistentes.

## Observabilidade

```bash
docker compose --profile observability up -d
```

- **Logs:** com `LOG_CHANNEL=json_structured` (padrão no compose), cada log é uma linha JSON em stderr: `message`, `level_name`, `datetime`, `context` (inclui o `trace_id` do `traceparent`, o mesmo do `X-Trace-Id`) e `extra` (`execution`: `http`, `queue`, `scheduler` ou `cli`; `user_id` quando há usuário autenticado, sem e-mail, nome ou token).
- **Métricas da borda:** `GET /edge/metrics` no gateway, em formato Prometheus, só para conexões de loopback (as demais recebem 403, sem considerar `X-Forwarded-For`). Não passa pelo rate limit nem pelo circuit breaker e não chega ao Laravel.

| Métrica | Tipo | Significado |
|---|---|---|
| `edge_requests_total{code}` | counter | Respostas enviadas ao cliente, da borda ou do upstream, por status (sem contar o próprio `/edge/metrics`). |
| `edge_rate_limited_total` | counter | Requisições recusadas com 429 pelo token bucket. |
| `edge_circuit_breaker_state` | gauge | `0` closed, `1` open, `2` half_open. |
| `edge_upstream_errors_total{kind}` | counter | Falhas do upstream: `connect`, `send`, `timeout`, `invalid_response`, `status_5xx`. |

- **Prometheus** (`docker/observability/prometheus.yml`) roda com `network_mode: service:app` e coleta `127.0.0.1:8080/edge/metrics` a cada 15s. A porta 9090 fica só na rede interna.
- **Grafana** fica em `http://127.0.0.1:3000`, com o datasource Prometheus provisionado (`docker/observability/grafana/provisioning/`). Defina `GRAFANA_ADMIN_PASSWORD` no `.env`.

```bash
curl -s http://127.0.0.1:8080/edge/metrics
```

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
scripts/        dev.sh e load-smoke.sh
```
