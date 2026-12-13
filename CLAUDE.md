# FastLaravel-FrameWork — Regras de Arquitetura

Aplicação Laravel 13 (PHP ^8.3). Este arquivo documenta as regras obrigatórias do projeto.
Toda alteração deve segui-las e passar na validação final antes de ser commitada.
Visão geral, endpoints e variáveis de ambiente: `README.md`.

## Arquitetura

```
cliente ──► :8080 rust/edge_gateway (std only)            ← única porta publicada
              rate limit (local ou compartilhado no Redis via RESP2) · Idempotency-Key 422/409 · circuit breaker 503 · traceparent/X-Trace-Id
              X-Request-Id · X-Edge-Latency-Us · GET /edge/metrics (Prometheus, só loopback; 403 fora)
            ──► 127.0.0.1:8000 Laravel 13 (Octane/FrankenPHP → FrankenPHP php-server → artisan serve)
                  FormRequest → DTO → Service → Repository (Eloquent) → Resource
                  RustLedgerBridge ──FFI──► rust/ledger_engine (HMAC-SHA256 encadeado; fallback PHP)
            ──► PostgreSQL 16 (ledger imutável e particionado por mês; leituras em DB_READ_HOST)   Redis 7 (filas, cache, locks atômicos)
            queue:work ×2 (carteiras, notificações, webhooks) · schedule:work (reconciliação 02:00, outbox 1 min, agendadas 1 min, partições mensal)
```

Desenvolvimento: `make dev` (SQLite + `artisan serve`). Produção: `docker compose up -d` (imagem do
`Dockerfile`, processos via `docker/supervisord.conf`).

## Regras de código

- **`declare(strict_types=1);`** em todo arquivo PHP novo ou modificado.
- **`final readonly class`** em DTOs, Services e Repositories (e Policies/Controllers sem estado).
  - Uma `readonly class` não pode herdar de classe não-readonly; por isso os controllers da API
    não estendem `App\Http\Controllers\Controller`.
- **Injeção de dependência via construtor** (Constructor Property Promotion), sempre tipada pela
  **interface** (`App\Repositories\Contracts\*`). O binding interface → implementação fica em
  `AppServiceProvider::register()`.
- **Sem helpers globais ocultos** (`request()`, `auth()`, `session()`) em Services e Repositories,
  e **sem estado mutável em propriedades estáticas** (compatibilidade com Octane).
- **`Model::shouldBeStrict(! $this->app->isProduction())`** ativo no `AppServiceProvider::boot()`
  (bloqueia lazy loading, atributos inexistentes e mass assignment silencioso fora de produção).

## Organização por domínio

Nada de arquivos genéricos na raiz das camadas: tudo em subpastas por domínio (ex.: `User`).

| Camada | Local | Responsabilidade |
|---|---|---|
| FormRequest | `app/Http/Requests/<Dominio>/` | `authorize()`, `prepareForValidation()` (higienização), `rules()` com `max:`, `toDto()` |
| DTO | `app/DTOs/<Dominio>/` | `final readonly`, `fromRequest()` lendo só `$request->validated()`, `#[\SensitiveParameter]` em segredos |
| Service | `app/Services/<Dominio>/` | Regra de negócio, transações (`DB::transaction`), locks, eventos |
| Repository | `app/Repositories/Contracts/` + `app/Repositories/Eloquent/` | Todas as queries Eloquent |
| Policy | `app/Policies/` | Autorização por recurso (anti-IDOR) |
| Resource | `app/Http/Resources/<Dominio>/` | Whitelist do que sai na resposta JSON |
| Controller | `app/Http/Controllers/Api/V1/` | Recebe FormRequest → `toDto()` → Service → Resource |
| Evento | `app/Events/<Dominio>/` | Eventos de domínio com `ShouldDispatchAfterCommit` |
| Listener | `app/Listeners/<Dominio>/` | `ShouldQueue` + idempotência via lock; registrado em `AppServiceProvider::boot()` (descoberta automática desligada em `bootstrap/app.php`) |
| Enum | `app/Enums/<Dominio>/` | Backed enums de domínio (ex.: `EntryType`, `PaymentStatus::canTransitionTo()`) |
| Exception | `app/Exceptions/<Dominio>/` | Exceções de domínio (`DomainException`) mapeadas para HTTP em `bootstrap/app.php` |
| Job | `app/Jobs/<Dominio>/` | Jobs de fila que só delegam ao Service (ex.: `ReconcileWalletsJob`, `ShouldBeUnique`) |
| Command | `app/Console/Commands/<Dominio>/` | Comandos Artisan finos sobre Services; agendamentos em `routes/console.php` |
| Borda (Rust) | `rust/edge_gateway/` | Reverse proxy std only: rate limit, fast-path de idempotência, circuit breaker, tracing W3C, Request-ID |
| Ponte nativa | `app/Services/Rust/` | Wrappers FFI `final readonly` com fallback PHP (ex.: `RustLedgerBridge`) |
| Ops | `app/Services/Ops/`, `app/DTOs/Ops/`, `app/Http/Resources/Ops/` | Saúde operacional (`OpsHealthService`); contrato em `docs/openapi.yaml` |
| SDK | `sdk/php/src/` (`FastLaravel\LedgerSdk\`), `sdk/typescript/src/client.ts` | Clientes tipados da API; vetores de assinatura em `sdk/test-vectors/` |
| Logging | `app/Logging/Ops/` | Processors do Monolog (`StructuredContextProcessor` do canal `json_structured`) |
| Middleware | `app/Http/Middleware/` | Globais em `bootstrap/app.php` (Trace Context, Security Headers) ou por rota (assinatura de payload HMAC/Ed25519, `EnsureUserIsAdminMiddleware`, `AdminAuditMiddleware` em `/ops/*`) |

Ledger financeiro: `LedgerEntry` é imutável em duas camadas: Eloquent (update/delete lançam
`LogicException`) e banco (triggers `BEFORE UPDATE/DELETE`, e `BEFORE TRUNCATE` no PostgreSQL; SQLite tem
as de UPDATE/DELETE; em outros drivers só a camada Eloquent protege). O saldo só muda via
`WalletRepositoryInterface::appendLedgerEntry()` dentro de transação, com carteiras travadas
(`lockForUpdate`) sempre em ordem crescente de `user_id` e mesma moeda. A carteira BRL é criada
pelo `CreateUserWalletListener` (fila) ao receber `UserRegistered` (só se o usuário ainda não tiver carteira).
Multi-moeda: uma carteira de topo por (`user_id`, `currency`) (hoje `unique(user_id, currency, shard_index)`, ver shards abaixo), moedas em
`App\Enums\Finance\Currency` (`BRL`, `USD`, `EUR`). `POST /api/v1/wallets` (`auth:sanctum` + `throttle:10,1,wallets`;
`CreateWalletRequest` → `CreateWalletDTO` → `CreateWalletService` → `WalletResource`) abre carteira com saldo zero; idempotente
por moeda (`firstOrCreateForUser`): nova → 201, já existente → 200 inalterada. Carteira principal = a de menor `id` (a do
cadastro): transferência, estorno, saque, `GET /wallet` e extrato continuam nela (`findByUserId`, `findByUserIdForUpdate()`
sem moeda, `findTwoForUpdateOrdered` via `MIN(id)` por usuário); o depósito credita a carteira da moeda informada
(`findByUserIdForUpdate($userId, $currency)`; sem carteira nessa moeda → 422).
Câmbio (`POST /api/v1/wallets/exchange`, assinatura + `auth:sanctum` + `throttle:20,1,exchange` + `Idempotency-Key`):
`ExchangeCurrencyRequest` (`from_currency`/`to_currency` no enum, `different`; `amount_cents` 1–100000000; `rate_micros`
inteiro 1–10¹², taxa × 1.000.000) → `ExchangeCurrencyDTO` → `ExchangeCurrencyService` → `ExchangeResource`.
`converted_cents = ExchangeCurrencyService::convert()` = ⌊amount × rate_micros / 1.000.000⌋ com `bcmul`/`bcdiv` escala 0
(nenhum `float`; o produto chega a 10²⁰ e estouraria o int64; o resto de centavo fica na origem); < 1 centavo →
`InvalidExchangeException` (422). Em `DB::transaction()`: `findByUserIdAndCurrenciesForUpdate()` trava as duas carteiras
do usuário em ordem crescente de `wallets.id`, sem carteira em uma das moedas → 422, saldo < valor → 422,
`appendLedgerEntry(DEBIT)` na origem e `(CREDIT)` na destino com o mesmo `reference_id` UUIDv7 (chaves
`{Idempotency-Key}:exchange_debit`/`:exchange_credit`; cada lançamento encadeado na cadeia HMAC da própria carteira) e
outbox `wallet.exchanged`. Repetição → 200; mesma chave com outra moeda/valor/valor convertido → 409. A taxa vem do
cliente: não há cotação no servidor. Exige a extensão `bcmath` (Dockerfile e CI).
Transferências: cada transferência grava um registro em `transfers` (status `PaymentStatus`) na mesma
transação dos lançamentos. Mudança de status só via `TransferRepositoryInterface`, validada por
`PaymentStatus::canTransitionTo()` (transição inválida → `InvalidTransferStateException`, HTTP 409).
Estorno (`POST /api/v1/transfers/{referenceId}/refund`, só o remetente): trava a linha da
transferência e depois exatamente as carteiras gravadas nela (`from_wallet_id`/`to_wallet_id`, via `lockInOrder()`, ordem
(`user_id`, `id`); o `to_wallet_id` pode ser um shard), exige saldo nessa carteira do destinatário e
grava novo par DEBIT/CREDIT com `reference_id` próprio (`refund_reference_id`).
Destino por chave: `to_key` (alternativa exclusiva ao `to_user_id`, `prohibits`) é normalizado em
`TransferFundsRequest::prepareForValidation()` (com `@`: trim + minúsculas; senão só dígitos, 10–13) e validado
só no formato; a própria chave (e-mail/telefone do usuário) → 422 de validação. O `TransferFundsService` resolve
via `UserRepositoryInterface::findByKey()` (telefone compartilhado é ambíguo → null; índice em `users.phone`);
chave inexistente, ambígua ou sem carteira → `InvalidRecipientKeyException` (422, mensagem única, sem
enumeração). A resposta traz `to_key` no lugar de `to_user_id`.
Transferências agendadas (`scheduled_transfers`: `id` UUIDv7, `user_id`, `from_wallet_id`/`to_wallet_id` (carteiras
principais na criação), `amount_cents`, `currency`, `recurrence` (`TransferRecurrence`: `once`, `weekly`, `monthly`),
`next_run_at`, `status` (`ScheduledTransferStatus`: `scheduled` → `completed`|`cancelled`, `canTransitionTo()`),
`last_error`; índices `next_run_at`, `(status, next_run_at)` e `(user_id, id)`). `POST /api/v1/transfers/scheduled`
(assinatura + `auth:sanctum` + `throttle:20,1,scheduled`; `CreateScheduledTransferRequest` (`to_user_id` ≠ próprio,
`amount_cents` 1–100000000, `recurrence`, `next_run_at` no futuro) → `CreateScheduledTransferDTO` (UTC, segundos inteiros)
→ `CreateScheduledTransferService` → `ScheduledTransferResource`, 201; sem carteira → 422; saldo e limites só na execução;
sem `Idempotency-Key`), `GET /api/v1/transfers/scheduled?cursor=` (`auth:sanctum` + `throttle:60,1,scheduled-list`; só os do
usuário, `id desc`, 25 por página; cursor sem `id` UUID → 422) e `DELETE /api/v1/transfers/scheduled/{scheduleId}`
(assinatura sobre o corpo enviado + `auth:sanctum` + `throttle:20,1,scheduled`; `CancelScheduledTransferService` trava a
linha, inexistente → 404, `ScheduledTransferPolicy::cancel()` (dono) senão 403, já cancelado → 200 inalterado,
concluído → 409). `finance:process-scheduled [--batch=50]` (a cada minuto, `ProcessScheduledTransfersCommand` →
`ProcessScheduledTransfersService::processDue()`): candidatos vencidos (`status = scheduled AND next_run_at <= now`, sem
lock) em lotes de 50 por keyset `(next_run_at, id)`; cada um é reivindicado na própria `DB::transaction()` por
`lockDue()` (`FOR UPDATE SKIP LOCKED` no PostgreSQL, `lockForUpdate()` nos demais; travado por outro processador → pulado),
para nenhuma transação segurar locks de carteira de vários agendamentos. Executa o `TransferFundsService` (savepoint)
com descrição `Transferência agendada` e Idempotency-Key UUIDv5 (namespace fixo) de `"{id}:{next_run_at Unix}"`: rodar
de novo a mesma ocorrência devolve a transferência original. `once` → `completed`; `weekly`/`monthly` avançam
`next_run_at` (`addWeek`/`addMonthNoOverflow`, até passar de agora: ocorrências perdidas não são repetidas) na mesma
transação. Recusa de negócio (`DomainException`/`InvalidArgumentException`: saldo, limite, velocity...) consome a
ocorrência e grava `last_error` (`once` → `cancelled`); falha de infraestrutura desfaz tudo, loga `error`, grava
`last_error` genérico e a ocorrência volta no próximo ciclo com a mesma chave.
Ordem global de locks: `scheduled_transfers` (processador agendado) → `transfers` (quando houver) → `wallets` por (`user_id`, `id`) crescente (o câmbio trava só
carteiras de um usuário, por `id`; a transferência trava a principal do remetente e o destino de crédito do destinatário
numa única query `lockInOrder()`).
Sharding de hot-wallets (migration `add_shards_to_wallets_table`): `wallets.parent_wallet_id` (FK nullable para `wallets`,
indexada) e `shard_index` (`unsignedSmallInteger`, 0 na carteira de topo, 1..N nos shards); unicidade
`unique(user_id, currency, shard_index)`. Shard = sub-carteira com o mesmo usuário e moeda, saldo e cadeia HMAC próprios
(a reconciliação os audita como qualquer carteira). Toda busca de carteira por usuário filtra `parent_wallet_id IS NULL`
(`topLevel()`). `POST /api/v1/ops/wallets/{walletId}/shard` (`auth:sanctum` + `EnsureUserIsAdminMiddleware` +
`throttle:10,1,ops-shard`; `ShardWalletRequest` (`shards` 1–64, padrão 8; `wallet_id` vem da rota) → `ShardWalletDTO` →
`App\Services\Ops\ShardWalletService` → `WalletShardsResource`): trava a carteira, shard de shard → 422
(`InvalidShardingException`), inexistente → 404, cria os shards que faltam até N (nunca remove): criou → 201, nada → 200.
Créditos: `findTransferWalletsForUpdate()` (transferência) e `findCreditTargetForUpdate()` (depósito) sorteiam com
`random_int` um shard da carteira de destino, se houver, e travam só ele (a linha da principal não entra na disputa);
`transfers.to_wallet_id` grava o shard. Saldo: `GET /api/v1/wallet` e `POST /api/v1/wallets` devolvem
`consolidatedBalance()` (principal + shards, `SUM` numa única instrução; `WalletSummaryDTO`) e o extrato lista os lançamentos
da principal e dos shards (`balance_after_cents` é o de cada sub-carteira). Débitos (transferência, saque, câmbio) e o
crédito do câmbio usam só a carteira principal: o saldo acumulado nos shards ainda não é varrido para ela.
Administrador: `users.is_admin` (boolean, padrão false, fora do `#[Fillable]`: só muda direto no banco);
`EnsureUserIsAdminMiddleware` → 403 `Acesso restrito a administradores.`
Tipos de atributos com cast (enums, datas) são declarados com `@property` no Model para o Larastan.

Webhooks (Transactional Outbox): `TransferFundsService` e `RefundTransferService` gravam em `outbox_webhooks`
(`transfer.completed` / `transfer.refunded`, `aggregate_id` = `reference_id` da transferência) na mesma
transação dos lançamentos, via `OutboxWebhookRepositoryInterface::enqueue()`. `finance:process-outbox` (a cada
minuto) trava as mensagens `pending` com `next_retry_at` vencido, reserva-as por 5 min e enfileira um
`DispatchOutboxWebhookJob` (`ShouldBeUnique` por id) para cada; o job só delega a `OutboxWebhookService::deliver()`.
Corpo `{"id","type","created_at","data"}` (idêntico entre tentativas; o receptor deduplica por `id`),
`X-Webhook-Timestamp` (Unix) e `X-Webhook-Signature` = hex de `hash_hmac('sha256', "{timestamp}.{corpo}", secret)`.
Redirects não são seguidos; resposta não-2xx ou falha de conexão/timeout incrementa `attempts` com backoff de
1, 2, 4 e 8 min; na 5ª falha vira `failed` (dead letter, log `error`). Config em `config/finance.php`
(`WEBHOOK_TARGET_URL`, `WEBHOOK_SIGNING_SECRET`, `WEBHOOK_TIMEOUT`); sem URL ou segredo nada é enviado.

Logs estruturados (`config/logging.php`, canal `json_structured`, ativado com `LOG_CHANNEL=json_structured`, padrão no
`docker-compose.yml`): driver `monolog`, `StreamHandler` em `LOG_JSON_STREAM` (padrão `php://stderr`), `JsonFormatter`
(uma linha JSON por registro) e os processors `PsrLogMessageProcessor` e `App\Logging\Ops\StructuredContextProcessor`.
O `trace_id` chega em `context` pelo `Log::shareContext()`; o processor grava em `extra` o `execution` (`http`, `queue`,
`scheduler` ou `cli`: `LOG_EXECUTION_CONTEXT`, lida com `getenv()` a cada processo para valer com `config:cache`, definida
por programa no `docker/supervisord.conf`; sem ela, `runningInConsole()` + `argv[1]` (`queue:*`, `schedule:*`, `octane:*`))
e o `user_id` (só o identificador, nunca e-mail/nome/token). O usuário é lido a cada registro, só se o `auth` já foi
resolvido e um guard já autenticou (`hasResolvedGuards()` + `hasUser()`): o log nunca dispara autenticação nem guarda
estado entre requisições (Octane), e qualquer exceção ali é engolida. Comandos de `Schedule::command()` rodam em
subprocesso com saída em `/dev/null`: o que eles logam em stderr não aparece no container.
Trace no Laravel: `TraceContextMiddleware` (global, `prepend` em `bootstrap/app.php`) lê o trace-id do
`traceparent` repassado pelo gateway (formato W3C validado; ausente/inválido → 32 hex aleatórios), faz
`Log::shareContext(['trace_id' => ...])` a cada requisição e devolve `X-Trace-Id` (inclusive em erros).
Assinatura de payload: `VerifyPayloadSignatureMiddleware` em `POST /api/v1/transfers` e
`POST /api/v1/transfers/{referenceId}/refund` exige `X-Timestamp` (Unix, |agora − ts| ≤ 60s) e `X-Signature` =
hex de `hash_hmac('sha256', "{timestamp}.{MÉTODO}.{path}.{corpo bruto}", config('finance.api_signing_secret'))`,
com `path` = `getPathInfo()` sem query string (ex.: `/api/v1/transfers`). Comparação com `hash_equals()`;
ausente, expirada, inválida ou `API_SIGNING_SECRET` vazio → 401 com a mesma mensagem. Dentro da janela de 60s
a repetição exata é contida pela `Idempotency-Key`. Nos testes use `Tests\Concerns\InteractsWithSignedApi`
(`postSigned()`); o segredo de teste está no `phpunit.xml`. O parâmetro do middleware escolhe o segredo
(`VerifyPayloadSignatureMiddleware::SECRETS`): padrão `api` (`API_SIGNING_SECRET`) e `:deposits`
(`DEPOSIT_WEBHOOK_SECRET`), para que quem tem o segredo dos clientes não consiga forjar depósitos. Nos testes,
`postSigned(..., signer: 'deposits')`.
Ed25519 (parceiros, `api_clients`: `id` UUID, `name`, `public_key_hex` (32 bytes em hex), `is_active`; cadastro direto
no banco, só a chave pública fica no servidor): com o header `X-Client-Id` presente o middleware não usa HMAC (sem
fallback): `X-Client-Id` precisa ser UUID (validado antes da query) de um cliente ativo
(`ApiClientRepositoryInterface::findActivePublicKeyHex()`), `X-Timestamp` na mesma janela de 60s e `X-Signature` = hex
(128) de `sodium_crypto_sign_detached()` da mesma mensagem `VerifyPayloadSignatureMiddleware::message()`, verificada com
`sodium_crypto_sign_verify_detached()` (extensão `sodium`, no CI e nas imagens oficiais do PHP). Vale mesmo com
`API_SIGNING_SECRET` vazio. Cliente inexistente/inativo, id malformado ou assinatura inválida → o mesmo 401. Só no perfil
`api`: `X-Client-Id` no webhook `:deposits` → 401 (`api_clients` não tem escopo). Nos testes, `ed25519Headers()`.

Cash-in (`POST /api/v1/webhooks/deposits`, sem `auth:sanctum`: a assinatura `:deposits` autentica o provedor):
`ProcessDepositRequest` → `ProcessDepositDTO` → `ProcessDepositService`. Idempotência por `external_transaction_id`
(chave do ledger `deposit:{id}`, `max:56`; a `Idempotency-Key` não é exigida): mesma entrega → 200 com o
lançamento original; mesmo id com outro usuário/valor/moeda → 409. Em `DB::transaction()`: `findByUserIdForUpdate`
na moeda do depósito (sem carteira nessa moeda → 422), `appendLedgerEntry(CREDIT)` e outbox `deposit.completed`.
Cash-out (`POST /api/v1/withdrawals`, assinatura + `auth:sanctum` + `throttle:20,1,withdrawal` + `Idempotency-Key`):
`WithdrawalRequest` → `RequestWithdrawalDTO` → `RequestWithdrawalService`. Em `DB::transaction()`: trava a carteira,
saldo < valor → `InsufficientFundsException` (422), `appendLedgerEntry(DEBIT)` imediato (bloqueio preventivo contra
gasto duplo enquanto o pagamento externo processa; chave `{Idempotency-Key}:withdrawal`) e outbox
`withdrawal.requested` com `destination` (sempre na carteira principal). Confirmação/estorno de saque falho ainda não existe.
O payload do outbox implementa `App\Contracts\Finance\WebhookPayload` (`aggregateId()`, `toArray()`).
Limites e velocity (`account_limits`, uma linha por usuário, `unique(user_id)`): `daily_limit_cents` (500000),
`nightly_limit_cents` (100000, janela 20:00–06:00), `single_tx_limit_cents` (200000), `pending_*_limit_cents` e
`effective_at`. Provisionados pelo `CreateUserWalletListener` junto com a carteira (`firstOrCreateForUser`); a migration
cria a linha padrão dos usuários existentes; sem linha valem os padrões (`AccountLimitsDTO::defaults()`). Horário local em
`finance.limits.timezone` (`LIMITS_TIMEZONE`, padrão `America/Sao_Paulo`). `PUT /api/v1/wallet/limits` (assinatura +
`auth:sanctum` + `throttle:10,1,limits`; `UpdateAccountLimitsRequest` (campos opcionais, ao menos um, 0–100000000) →
`UpdateAccountLimitsDTO` → `UpdateAccountLimitsService` → `AccountLimitsResource`): em transação com a linha travada,
primeiro aplica pendências vencidas; valor ≤ atual vale na hora (e descarta a pendência daquele campo), valor maior vira
pendente com `effective_at` = agora + 24h (`INCREASE_GRACE_HOURS`). Pendência vencida é aplicada ao ler
(`AccountLimitsDTO::matured()`), sem job. `TransactionPolicyGuardService` roda no `TransferFundsService` e no
`RequestWithdrawalService` dentro da transação, depois do lock das carteiras e antes do teste de saldo:
`assertTransferAllowed()` / `assertWithdrawalAllowed()` → `TransactionLimitExceededException` (422) para valor >
`single_tx_limit_cents`, débitos desde o início da noite + valor > `nightly_limit_cents` (só entre 20h e 6h) e débitos
desde a meia-noite local + valor > `daily_limit_cents`; as somas vêm do ledger (`TransactionPolicyRepositoryInterface::sumDebitsSince()`,
todo `DEBIT` da carteira principal, inclusive câmbio e estorno; índice `(wallet_id, created_at)`). Velocity: ≥ 3 débitos
iguais (mesmo valor e mesmo destinatário, contando os shards dele; no saque, mesmo `destination`) nos últimos 5 minutos →
`VelocityLimitExceededException` (429, `Retry-After: 300`). Replay idempotente é resolvido antes do guard.

Ops (`OpsController`, `GET /api/v1/ops/health`, `auth:sanctum` + `throttle:60,1,ops`): `OpsHealthService` reúne
`RustLedgerBridge::isNative()`/`engine()`, `currentKeyVersion()` (sem chave configurada → `null`),
`OutboxWebhookRepositoryInterface::countByStatus()` (`pending`/`failed`; índice em `outbox_webhooks.status`) e
`DatabaseHealthRepositoryInterface::probe()` (`SELECT 1` no PDO de escrita e no de leitura; falha → `ok=false`, sem a
mensagem do driver) → `OpsHealthResource`. Degradado (banco inacessível ou chave HMAC ativa ausente) → 503; o fallback
PHP do motor e dead letters não degradam. Qualquer usuário autenticado vê o endpoint (o papel de administrador só protege o sharding).
Audit log (`admin_audit_logs`: `id`, `actor_user_id` (sem FK: sobrevive ao usuário), `action` (nome da rota, senão
`MÉTODO path`), `method`, `path`, `ip_address`, `trace_id`, `payload_hash` (sha256 hex do corpo bruto, nunca o corpo),
`status_code`, `created_at`): imutável como o ledger, no Eloquent (`AdminAuditLog` lança `LogicException` em
update/delete) e no banco (triggers `BEFORE UPDATE/DELETE`, e `BEFORE TRUNCATE` no PostgreSQL; SQLite só UPDATE/DELETE).
As rotas `/api/v1/ops/*` ficam num grupo `prefix('ops')` com `['auth:sanctum', AdminAuditMiddleware::class]` antes dos
middlewares de cada rota: grava toda chamada autenticada depois da resposta (inclusive 403 do administrador, 422 e
429; 401 não), com o trace-id do atributo `TraceContextMiddleware::TRACE_ID_ATTRIBUTE`, via
`AdminAuditLogRepositoryInterface::record()`. Falha ao gravar não derruba a resposta (o health precisa responder com o
banco fora): log `critical`. Rota nova em `/api/v1/ops/` entra no grupo (`AdminAuditLogTest` confere todas).
OpenAPI: `docs/openapi.yaml` (3.1) é o contrato de todas as rotas, servido por `OpsController::openApi()` em
`GET /api/v1/docs/openapi.yaml` (público fora de produção; em produção exige token Sanctum, checado no controller para
não depender do ambiente no `route:cache`). Rota nova ou alterada exige atualizar o arquivo: `OpenApiDocsTest` falha se
um método + caminho de `api/` não estiver em `paths`, e o CI valida com `openapi-spec-validator`.

Consulta (`WalletController`, `auth:sanctum` + `throttle:60,1,wallet`; o prefixo separa o contador por usuário
do das transferências): `GET /api/v1/wallet` → `WalletResource` (`balance_cents`, `currency`) e
`GET /api/v1/wallet/entries?type=credit|debit&cursor=...` → `LedgerEntryResource::collection` paginada por cursor
(`WalletRepositoryInterface::paginateLedgerEntries()`, `id desc`, 25 por página, `meta.next_cursor`; índice
`(wallet_id, id)`). Nenhuma rota recebe id de carteira: o escopo é sempre `$request->user()->id` (sem IDOR);
cursor forjado → 422 no `ListLedgerEntriesRequest`; usuário sem carteira → 404.
Read/write splitting (`pgsql`): leituras em `DB_READ_HOST` (fallback `DB_HOST`), escritas em `DB_HOST`,
`sticky => true`. Transações e `lockForUpdate()` sempre usam o primário; leituras fora de transação (ex.:
caminho rápido de idempotência, extrato) podem ver a réplica atrasada.

Particionamento (só PostgreSQL; migration `partition_ledger_entries_by_month`, no-op nos demais drivers):
`ledger_entries` é `PARTITION BY RANGE (created_at)` com partições mensais `ledger_entries_yAAAAmMM` e
`ledger_entries_default`. PK `(id, created_at)` (id da mesma sequence; `created_at` NOT NULL). Como UNIQUE
global em `idempotency_key` é impossível numa tabela particionada, a trigger `BEFORE INSERT`
`ledger_entries_claim_idempotency_key` grava a chave em `ledger_entry_idempotency_keys` (PK, imutável) na mesma
transação: duplicata → SQLSTATE 23505 → `UniqueConstraintViolationException`, como antes. Triggers de
UPDATE/DELETE ficam no pai (valem para todas as partições); TRUNCATE exige trigger em cada partição, criada
junto com ela. `finance:ensure-ledger-partitions [--months=2]` (mensal, dia 1 às 03:00; `LedgerPartitionService`
→ `LedgerPartitionRepositoryInterface`) cria o mês atual e os 2 seguintes, idempotente, com `lock_timeout` de
5s. Se a default já tiver linhas do mês, a partição não é criada (exigiria mover lançamentos imutáveis):
status `blocked`, log `critical` e exit 1. Toda partição nova precisa do trigger anti-TRUNCATE; `DETACH`/`DROP`
de partição não é bloqueado por trigger (restrinja por permissão no banco). A conversão trava a tabela
(`ACCESS EXCLUSIVE`) e copia os dados: em produção, rode numa janela de manutenção.

Reconciliação diária (02:00, `finance:reconcile-wallets`): compara `wallets.balance_cents` com a soma
do ledger na mesma instrução SQL; divergências disparam `WalletDiscrepancyDetected` e log `critical`.
Use `php artisan finance:reconcile-wallets --sync` para auditar na hora (exit code 1 se divergir).

Cadeia de hash (tamper-evidence): cada `LedgerEntry` grava `entry_hash` = HMAC-SHA256(chave da
`key_version`, `"LEDGERv2" | key_version u16 BE | wallet_id i64 BE | type u8 (1=credit, 2=debit) |
amount u64 BE | balance_after i64 BE | len(reference_id) u16 BE | reference_id | previous_hash[32]`),
gênese = 32 bytes zero; a carteira ancora a ponta em `wallets.last_entry_hash`. O hash é calculado só
em `appendLedgerEntry()`, com `LEDGER_HMAC_CURRENT_VERSION`, gravada em `ledger_entries.key_version`.
Chaves por versão em `LEDGER_HMAC_KEYS='{"1":"base64:...","2":"..."}'`. Rotação: adicione a versão nova,
mantenha as antigas (verificam o histórico) e aponte `LEDGER_HMAC_CURRENT_VERSION` para a nova; a versão
nunca pode diminuir numa cadeia. A reconciliação reverifica a cadeia de cada carteira em chunks até o
`last_entry_id` lido no mesmo SELECT do saldo; violações (`ChainVerificationStatus`: `hash_mismatch`,
`balance_mismatch`, `missing_hash`, `anchor_mismatch`, `unknown_key_version`, `key_version_regression`)
disparam `LedgerChainViolationDetected` e log `critical`. Não cobre `description`/`idempotency_key`.

Motor Rust (`rust/ledger_engine/`, std only, sem dependências): `cdylib` com `compute_entry_hash`,
`verify_ledger_batch` e `ledger_engine_abi_version` (ABI 2; um lote por `key_version`). Build: `cargo build --release` (gera
`target/release/libledger_engine.so`, ignorado no git; o CI/deploy precisa compilá-lo). O
`App\Services\Rust\RustLedgerBridge` carrega a lib via FFI e cai no fallback PHP (`hash_hmac`,
byte-idêntico) se a extensão, o arquivo ou a versão de ABI faltarem. Com `ffi.enable=preload` (padrão)
FFI só funciona no CLI (filas, scheduler, artisan); no FPM roda o fallback. Config em `config/finance.php`
(`LEDGER_ENGINE_NATIVE`, `LEDGER_ENGINE_PATH`). Os métodos FFI são tipados para o PHPStan em
`stubs/ffi_ledger_engine.stub`; qualquer função nova no `CDEF` precisa ser declarada lá.

Edge Gateway (`rust/edge_gateway/`, binário std only): reverse proxy na frente do Laravel
(`EDGE_LISTEN`, padrão `127.0.0.1:8080` → `EDGE_UPSTREAM`, padrão `127.0.0.1:8000`). Antes de acordar
o PHP aplica: token bucket por IP e por `Authorization` (`EDGE_RATE_BURST`/`EDGE_RATE_PER_SEC` → 429 com
`Retry-After`; compartilhado entre instâncias com `EDGE_REDIS_URL`, abaixo), formato UUID v4/v7 do `Idempotency-Key` em `POST /api/v1/transfers` (422) e bloqueio de
duplicatas em voo por credencial+chave (409). Injeta `X-Request-Id` (UUIDv7, repassado ao upstream) e
`X-Edge-Latency-Us` em toda resposta; sobrescreve `X-Forwarded-For`/`-Proto` e remove os demais
`X-Forwarded-*`. Uma requisição por conexão (`Connection: close`); `Transfer-Encoding` no pedido → 501.
Tracing W3C (`src/tracing.rs`): `traceparent` válido mantém o trace-id e ganha um span novo da borda; ausente
ou inválido inicia trace novo (`00-<32hex>-<16hex>-01`) e descarta o `tracestate`. O `traceparent` é sempre
reescrito para o upstream e o trace-id volta em `X-Trace-Id` em toda resposta (inclusive 422/429/503 da borda).
Circuit breaker (`src/circuit_breaker.rs`, `Arc<CircuitBreaker>` com `Mutex`): falha = erro de conexão/leitura
com o upstream ou status ≥500 (4xx conta como sucesso). Abre com `EDGE_CB_FAILURE_THRESHOLD` (5) falhas
consecutivas ou taxa > `EDGE_CB_FAILURE_RATE` (0.5) com ≥ `EDGE_CB_MIN_REQUESTS` (10) na janela deslizante
`EDGE_CB_WINDOW_MS` (10000); aberto responde 503 com `Retry-After` sem tocar o upstream por `EDGE_CB_OPEN_MS`
(15000); depois Half-Open libera uma única sonda (as demais recebem 503): status <500 fecha, falha reabre.
Métricas (`src/metrics.rs`, `Metrics` em `State`): `GET`/`HEAD /edge/metrics` (caminho normalizado) é tratado antes do
rate limit e do circuit breaker e nunca chega ao upstream; só responde ao par TCP em loopback (`127.0.0.0/8`, `::1`,
`::ffff:127.x`, `is_loopback_peer()`; cabeçalhos como `X-Forwarded-For` não contam), os demais recebem 403 JSON; outro
método de loopback → 405 com `Allow`. Texto Prometheus 0.0.4: `edge_requests_total{code}` (toda resposta enviada ao
cliente, da borda via `respond()` ou do upstream; o próprio `/edge/metrics` não conta), `edge_rate_limited_total` (429 do
rate limit, local ou compartilhado), `edge_circuit_breaker_state` (gauge `0` closed, `1` open, `2` half_open, de `CircuitBreaker::state()`) e
`edge_upstream_errors_total{kind}` (`connect`, `send`, `timeout`, `invalid_response`, `status_5xx`: as mesmas falhas que o
breaker conta). Contadores em memória, zerados a cada reinício do gateway.
Rate limit distribuído (`src/redis_store.rs` + `SharedRateLimiter`/`Limiter` em `src/rate_limit.rs`): com
`EDGE_REDIS_URL` (`redis://[[usuário]:senha@]host[:porta][/db]`; `rediss://` recusado; a senha nunca aparece em log/`Debug`)
o gateway fala RESP2 direto sobre `TcpStream` (cliente próprio: `encode_command`/`parse` incremental com limites de tamanho e
profundidade, pool de conexões, `AUTH`/`SELECT` no handshake, `incr`/`pexpire`/`get`/`set`), com `EDGE_REDIS_TIMEOUT_MS` (50)
em conexão, escrita e leitura. Janela deslizante aproximada sobre duas janelas fixas: um pipeline por requisição com
`INCR edge:rl:{ip}:{janela}` + `PEXPIRE` (2 × janela) + `GET` da janela anterior, para o IP e para a credencial
(`edge:rl:cred:{fnv1a64 hex}:{janela}`: o token nunca vai ao Redis); estimativa = anterior × fração restante + atual ≤
`EDGE_RATE_BURST`, toda requisição conta (inclusive as recusadas) e o `Retry-After` vem de `sliding_window()`. Janela =
`EDGE_RATE_WINDOW_MS` ou `burst / rate_per_sec` (mínimo 1s, `Config::effective_rate_window()`), índice pelo relógio de parede
(`SystemTime`), então as instâncias precisam de NTP. Fallback: sem `EDGE_REDIS_URL`, ou se o Redis falhar (rede, timeout ou
protocolo), a requisição usa na hora o token bucket local da instância; o `RedisStore` fica fora por `EDGE_REDIS_RETRY_MS`
(1000, uma só sonda depois, log uma vez na queda e na volta). Conexão ociosa fechada pelo servidor é trocada por uma nova
uma vez (timeout não repete). Testes: unitários do codec/URL/janela e `tests/redis.rs` (servidor RESP falso com parser
próprio: contador compartilhado entre dois gateways, Redis inacessível, queda e volta, Redis travado).
O Laravel continua sendo a fonte da verdade da idempotência. `bootstrap/app.php` confia em proxies só em
loopback (`trustProxies`), para o `throttle` por IP enxergar o cliente real.
Build/execução: `cargo build --release` e `rust/edge_gateway/target/release/edge_gateway`.

Regras de entrada: proibido `$request->all()` e arrays crus entre camadas. Models contêm apenas
configuração (`#[Fillable]`, `#[Hidden]`), `casts()` e relacionamentos — nenhuma regra de negócio.

## Developer Experience

- **Scaffold:** `php artisan make:domain-feature Order/CreateOrder` (`app/Console/Commands/Dev/`, stubs em
  `stubs/domain-feature/`) gera `Http/Requests/Order/CreateOrderRequest` (`authorize`, `prepareForValidation`,
  `rules` com `max:`, `toDto`), `DTOs/Order/CreateOrderDTO` (`final readonly`, `fromRequest` via `validated()`),
  `Services/Order/CreateOrderService` (`final readonly`, `DB::transaction`), `Http/Resources/Order/OrderResource`
  e `tests/Feature/Order/CreateOrderTest`, todos com `strict_types`, prontos para Pint e PHPStan nível 8.
  Arquivo existente é mantido (o Resource do domínio é compartilhado entre ações); `--force` sobrescreve.
  Depois: campos reais, repositório pela interface + binding, Policy, rota e Controller. Mude o padrão nos stubs.
- **Testes de rotas assinadas:** `Tests\Concerns\InteractsWithSignedApi`. `postSigned($uri, $data)` gera
  `Idempotency-Key` (UUIDv7, um passado em `$headers` prevalece), `X-Timestamp` e `X-Signature`;
  `signedPostJson()` só assina (para testar a validação da `Idempotency-Key`).
- **Carga e caos (`tests/load/`, `make load-test`):** `scripts/load-smoke.sh` roda contra a stack já no ar
  (`GATEWAY_URL`, padrão `http://127.0.0.1:8080`; `LARAVEL_URL`, padrão `http://127.0.0.1:8000`), só com `curl`
  paralelo (`xargs -P`), `openssl`, `jq` e `php`, lendo banco e segredos do mesmo `.env`/`APP_ENV` da stack.
  Fases: contas via `php artisan dev:load-fixtures --users= --balance= --output= [--ttl=]` (usuário + carteira +
  saldo por `ProcessDepositService`, ou seja, pelo ledger; tokens Sanctum com expiração gravados num JSON 0600, nunca
  no terminal; recusado em produção); rajada de `GET /api/v1/wallet`; transferências assinadas concorrentes por id,
  e-mail e telefone (aceita 201, 422 só de saldo insuficiente ou limite e 429) e a mesma `Idempotency-Key` ×10 em paralelo
  (um único 201, demais 200/409, um único `reference_id`); borda num gateway próprio (`LOAD_EDGE_PORT`, 18081,
  burst 30): chave inválida → 422 do gateway, flood → 429 com `Retry-After`, p95 < 50ms; caos num gateway
  (`LOAD_CHAOS_GATEWAY_PORT`, 18082; limiar 3, aberto 2s) diante de `tests/load/chaos-upstream.php` (`php -S` em
  `LOAD_CHAOS_UPSTREAM_PORT`, 18090; `POST /__chaos/mode` `up|down|slow`, contador `hits`): Closed → 500 ×3 → Open
  (503 + `Retry-After`, upstream intocado) → Half-Open (uma sonda, 4 × 503) → Closed; k6, se instalado; por fim
  soma dos saldos conservada e `finance:reconcile-wallets --sync` sem divergência. Exit 1 em qualquer falha.
  `artisan serve` só repassa `APP_ENV` (e `PHP_CLI_SERVER_WORKERS`) ao servidor: para outro banco use um
  `.env.<APP_ENV>` (fora do git) e `APP_ENV=<env>` nos dois lados; para concorrência real,
  `PHP_CLI_SERVER_WORKERS=8 php artisan serve` (exige `pcntl`/`posix`) e PostgreSQL (o SQLite serializa escritas).
  Os limites do gateway principal (`EDGE_RATE_*`) e o `throttle` por usuário também geram 429: o smoke os tolera
  nas fases de volume. `tests/load/k6_financial_stress.js` (cenários `wallet_reads`, `transfers`, `edge_flood`; HMAC
  via `k6/crypto`, UUIDv4, `traceparent`; thresholds: p95 do flood < 50ms, 0 status inesperado, saldo total
  conservado entre `setup` e `teardown`) e `tests/load/k6_chaos_breaker.js` usam as mesmas contas (`ACCOUNTS_FILE`)
  e o mesmo upstream de caos; nenhum dos dois exige downloads para o smoke funcionar.
- **Teste manual:** `php artisan dev:signed-curl POST /api/v1/transfers '{"to_user_id":2,...}' --token=...`
  imprime um `curl` para o gateway (`--url`, padrão `http://127.0.0.1:8080`) com `X-Timestamp`, `X-Signature` e
  `Idempotency-Key`; o corpo é enviado exatamente como assinado e a query string fica fora da assinatura.
  Expira em 60s; recusado em produção ou sem `API_SIGNING_SECRET`.

## SDKs (`sdk/`)

- **Regra comum:** os dois clientes seguem `docs/openapi.yaml`. Toda escrita gera Idempotency-Key (UUIDv4, ou a
  informada para reenvio), X-Timestamp, X-Signature e traceparent W3C (o informado é propagado; ausente ou inválido
  inicia um trace novo). O corpo JSON é serializado uma única vez e enviado exatamente como assinado. Campos e ordem
  são fixos (destino, `amount_cents`, `description`), sem escapar `/` nem Unicode; o estorno envia `{}`.
- **Leituras:** GET sai sem assinatura e sem Idempotency-Key.
- **Respostas:** HTTP 200 numa escrita significa `replayed = true`. `getOpsHealth()` devolve o corpo também em 503
  (degradado). Cada SDK tem erros tipados próprios, listados abaixo.
- **Uso:** só no servidor, porque o segredo de assinatura não pode ir para o cliente final.
- **Mudança na API:** rota ou campo novo exige atualizar `docs/openapi.yaml` e os dois SDKs.
- **PHP** (`sdk/php/src/`, namespace `FastLaravel\LedgerSdk\`):
  - `LedgerEdgeClient` é `final readonly` sobre `Illuminate\Http\Client\Factory`, sem seguir redirects, com timeout.
  - Métodos: `getWallet()`, `listEntries(?EntryType, ?cursor)`, `transfer(TransferInput::toUser()|toKey())`,
    `refundTransfer()`, `requestWithdrawal(WithdrawalInput)`, `createWallet(currency)`,
    `exchangeCurrency(ExchangeInput)`, `updateLimits(LimitsInput)` (devolve `AccountLimits`),
    `scheduleTransfer(ScheduledTransferInput)`, `listScheduledTransfers(?cursor)`, `cancelScheduledTransfer(id)` (DELETE assinado
    sobre `{}`; os três devolvem o modelo, sem `WriteResult`), `shardWallet(walletId, shards)` (token de administrador) e
    `getOpsHealth()`. As escritas devolvem
    `WriteResult<T>` (`data`, `replayed`, `idempotencyKey`, `traceId`).
  - Modelos `final readonly` com `fromArray()` validado por `Models\Json`: campo fora do contrato →
    `UnexpectedResponseException`.
  - Erros:

    | Status | Exceção |
    |---|---|
    | 401 | `AuthenticationException` |
    | 409 | `ConflictException` |
    | 422 | `ValidationException` (`errors` por campo) |
    | 429 | `RateLimitException` (`retryAfter`) |
    | 503 | `ServiceUnavailableException` (`retryAfter`) |
    | rede | `TransportException` (status 0) |
    | demais | `LedgerEdgeException` (base, com `traceId`/`requestId`) |

  - `sdk/php/composer.json` declara PHP ^8.4. O código roda em 8.3 e é analisado pelo PHPStan nível 8 (path `sdk/php/src/`).
  - O autoload está em `autoload-dev` do `composer.json` da raiz.
- **TypeScript** (`sdk/typescript/`):
  - Zero dependências em runtime: `fetch` + Web Crypto. Mesmos métodos e tipos com os nomes de campo do JSON.
  - Erros: `AuthenticationError`, `ConflictError`, `ValidationError`, `RateLimitError`, `ServiceUnavailableError`,
    `TransportError` e `UnexpectedResponseError`, todos derivados de `LedgerEdgeError`.
  - Node ≥ 22.18 executa o `.ts` direto (type stripping): por isso só sintaxe apagável (`erasableSyntaxOnly`:
    sem `enum`, namespaces ou parameter properties) e imports com extensão `.ts`.
  - Testes: `node --test 'test/*.test.ts'`, sem instalar nada.
  - `typescript` e `@types/node` são devDependencies opcionais, só para `tsc --noEmit` (`npm ci` em `sdk/typescript`).
- **Assinatura byte a byte:**
  - `sdk/test-vectors/signature.json` foi calculado fora dos dois SDKs (Python `hmac`).
  - `tests/Feature/Sdk/SignatureVectorsTest.php` confere `PayloadSigner`, `VerifyPayloadSignatureMiddleware::sign()`
    e o middleware real: aceita o vetor e recusa com um byte a mais.
  - O mesmo teste verifica que o cliente PHP envia exatamente o corpo e a assinatura do vetor.
  - `sdk/typescript/test/signature.test.ts` faz o mesmo no TS, com `node:crypto` como implementação independente.
- **Teste ponta a ponta:** `tests/Feature/Sdk/LedgerEdgeClientTest.php` liga o fake do Http Client ao kernel do
  Laravel, passando por rotas, middleware, Sanctum e banco.

## Validação obrigatória

```sh
./vendor/bin/phpstan analyse   # Larastan, level 8, paths: app/ e sdk/php/src/, phpVersion 8.4 (independe do PHP local)
./vendor/bin/pint              # formatação (preset Laravel)
python3 -m openapi_spec_validator docs/openapi.yaml   # contrato OpenAPI 3.1 (pip install openapi-spec-validator)
php artisan test               # suíte completa (SQLite; testes de PostgreSQL são pulados)
(cd sdk/typescript && node --test 'test/*.test.ts')   # SDK TS (Node >= 22.18); tsc --noEmit após npm ci
DB_CONNECTION=pgsql DB_HOST=... php artisan test   # mesma suíte no PostgreSQL 16, inclusive particionamento
(cd rust/ledger_engine && cargo test --offline && cargo clippy --all-targets -- -D warnings && cargo build --release)
(cd rust/edge_gateway && cargo test --offline && cargo clippy --all-targets -- -D warnings && cargo build --release)
```

Equivalente via `Makefile` (`make help` lista os alvos):

| Comando | O que faz |
|---|---|
| `make build-rust` | `cargo build --release` do `ledger_engine` (`.so` do FFI) e do `edge_gateway` |
| `make lint-all` | Clippy `-D warnings` nos dois crates, `pint --test`, PHPStan nível 8 (`app/` + `sdk/php/src/`) e `tsc --noEmit` do SDK TS quando instalado |
| `make test-all` | Compila os crates (evita `.so` com ABI antiga) e roda `cargo test` nos dois, `php artisan test` e `node --test` do SDK TS |
| `make release-check` | `scripts/release-check.sh`: auditoria de release (abaixo); exit 1 se qualquer etapa falhar |
| `make production-audit` | `scripts/production-audit.sh`: gate de produção (abaixo): Red Team + suíte, hot-wallet e caos numa stack própria |
| `make dev` | `scripts/dev.sh`: Laravel em `LARAVEL_UPSTREAM` (padrão `127.0.0.1:8000`; Octane se instalado, senão `artisan serve`), `queue:work` e o gateway em `EDGE_LISTEN` (padrão `127.0.0.1:8080`). Ctrl+C ou a queda de qualquer processo encerra todos |
| `make reconcile` | `php artisan finance:reconcile-wallets --sync` (saldos + cadeia HMAC; exit 1 se divergir) |
| `make prod-up` | Compila, `config:cache`/`route:cache`/`event:cache` e sobe `docker/supervisord.conf` |
| `make feature name=Dominio/Acao` | `php artisan make:domain-feature`: gera a feature nas camadas do projeto (abaixo) |
| `make load-test` | `scripts/load-smoke.sh`: carga, borda (422/429, p95 < 50ms), caos no circuit breaker e reconciliação contra a stack no ar |
| `make signed-curl method=POST path=/api/v1/... [payload='{...}'] [token=...]` | `php artisan dev:signed-curl`: imprime curl assinado |

Release check (`scripts/release-check.sh`, `make release-check`): roda todas as etapas mesmo após uma falha e imprime
um relatório (`OK`/`FALHOU`/`PULADA` com detalhe e tempo; `PULADA` = ferramenta ausente, não reprova; nada é baixado):
1. `make lint-all`; 2. `make test-all` (resume os totais de Rust, PHPUnit e SDK TS); 3. segurança em `git ls-files`: nenhum
`.env` além do `.env.example`, nenhuma chave privada (cabeçalho PEM/OpenSSH/PGP no conteúdo via `git grep`, ou nomes
`*.pem`, `*.key`, `*.p12`, `*.pfx`, `*.jks`, `id_rsa`/`id_ed25519`…) e nenhum binário (`.so`, `.dylib`, `.dll`, `.a`, `.o`,
`.exe` ou cabeçalho ELF/Mach-O/PE); 4a. `docker compose config --quiet` do arquivo com e sem `--profile observability`
(valores fictícios para as variáveis `:?`; sem Docker, PyYAML + serviços esperados); 4b. `docker/supervisord.conf` via
`configparser` (`[supervisord]`, `command` em cada `[program:*]`, caminhos `/var/www/html/...` do repositório existentes
exceto `target/`, `environment` `CHAVE="valor"` separado por vírgula); 4c. `openapi-spec-validator` (sem ele, YAML +
`openapi: 3.1` + `paths`). Arquivo novo que precise ser versionado e caia numa dessas regras (ex.: fixture de chave em
teste) exige ajustar o script, não contorná-lo. Antes de um release, rode também a suíte no PostgreSQL.

Production Readiness Gate (`scripts/production-audit.sh`, `make production-audit`; exit 1 em qualquer falha, relatório
numérico no fim). Banco: PostgreSQL se `AUDIT_DB_HOST` estiver definido (`AUDIT_DB_PORT`, `AUDIT_DB_DATABASE` (padrão `fl_audit`),
`AUDIT_DB_USERNAME`, `AUDIT_DB_PASSWORD`; prefixo próprio para nunca apagar o banco dos `DB_*` do shell, porque esse banco
é APAGADO por `RefreshDatabase` e `migrate:fresh`), senão SQLite temporário. Recusa `APP_ENV=production` e portas ocupadas.
1. `php artisan test --filter=RedTeamSecurityAuditTest` e a suíte completa (no PostgreSQL com `--fail-on-skipped`; no SQLite os
testes usam o `:memory:` do `phpunit.xml`). 2. Stack própria configurada só por variáveis de ambiente (prevalecem sobre o
`.env`; `APP_CONFIG_CACHE`/`APP_ROUTES_CACHE`/`APP_EVENTS_CACHE` em caminhos vazios para ignorar caches; `APP_ENV=local`,
segredos, chave HMAC e `APP_KEY` aleatórios por execução e nunca impressos; `QUEUE_CONNECTION=database`, `CACHE_STORE=file`,
`BCRYPT_ROUNDS=4`, logs `json_structured` em arquivo): Laravel via `php -S` + `server.php` do framework (o `artisan serve`
não repassa variáveis), com `PHP_CLI_SERVER_WORKERS` (`AUDIT_PHP_WORKERS`, 8 no PostgreSQL; 1 no SQLite, que não aceita
escritores concorrentes, com `journal_mode=WAL`), `queue:work` e o gateway (`AUDIT_GATEWAY_PORT` 8080 → `AUDIT_LARAVEL_PORT`
8000, rate limit afrouxado, breaker com limiar 3, aberto 2s e `EDGE_CB_MIN_REQUESTS` alto para só o limiar valer), cada um
com `setsid` para o encerramento derrubar o grupo (inclusive os workers do `php -S`). Contas via `dev:load-fixtures`
(`AUDIT_HOT_REQUESTS`+1, `AUDIT_BALANCE`), com a fila do cadastro drenada (`queue:work --stop-when-empty`) antes da
medição. 3. Hot-wallet: `AUDIT_HOT_REQUESTS` (100) transferências assinadas antes do disparo (configs `curl -K`) e
disparadas juntas (`xargs -P`) de remetentes distintos para a carteira da conta 0; exige 100 × 201, `reference_id`
distintos, saldo do destino = inicial + soma, soma de todos os saldos conservada e `finance:reconcile-wallets --sync` com 0
centavos (soma de |diferença| da tabela) e 0 violações HMAC em `motor: rust-ffi`; p50/p95/p99/máx por nearest-rank sobre
`time_total`. Todas disputam o `lockForUpdate` da mesma carteira: a vazão medida é a do caminho serializado. 4. Caos:
`AUDIT_TRAFFIC_LOOPS` (4) clientes em `GET /up` pela borda; derruba o Laravel, exige o primeiro 503 em ≤ 1s com no máximo
limiar + clientes falhas antes, `Retry-After` em todo 503, nenhum 200 durante a queda e só as sondas do Half-Open chegando ao
upstream; religa e exige 200 automático, nenhum não-200 depois, `edge_circuit_breaker_state 0`, uma transferência 201 e
nova reconciliação limpa. Em falha, os logs vão para `storage/logs/production-audit-<data>/` (sem tokens).
Red Team (`tests/Feature/Security/RedTeamSecurityAuditTest.php`, tokens Sanctum reais e bytes crus): replay após 61s (e
dentro da janela só replay idempotente 200), pacote interceptado e pré-assinado; bit-flipping no corpo, assinatura,
timestamp e rota → 401; IDOR (estorno alheio 403, transferência inexistente 404, parâmetros e cursor forjados ignorados,
cursor inválido 422) e enumeração por chave (mesmo 422); `UPDATE`/`DELETE`/`TRUNCATE` via `DB::statement` (no SQLite,
`DELETE` sem `WHERE` no lugar do `TRUNCATE`) e `truncate()` do Query Builder barrados pelas triggers, Eloquent barrado pela
`LogicException`, ledger byte a byte igual; saldo alterado sem lançamento → `WalletDiscrepancyDetected` com diferença exata,
e hash intermediário reescrito com as triggers derrubadas → `LedgerChainViolationDetected` (`hash_mismatch` no lançamento).

CI (`.github/workflows/ci.yml`, push em `main`/`claude/**` e pull requests; os demais workflows vêm do
esqueleto do Laravel): job `rust` (matriz `ledger_engine`/`edge_gateway`, toolchain **1.85** igual ao Dockerfile,
cache do Cargo, `cargo clippy --locked --all-targets -- -D warnings` e `cargo test --locked`) e job `laravel`
(PHP 8.4 com `pdo_pgsql`, `ffi`, `pcntl`, `mbstring`, `bcmath`, `sodium`; service `postgres:16-alpine` com `pg_isready`;
`cargo build --release` do `ledger_engine`, `composer install`, validação do `docs/openapi.yaml`, Pint, PHPStan e `php artisan test --fail-on-skipped`
contra o PostgreSQL, seguido de `finance:reconcile-wallets --sync` exigindo `motor: rust-ffi`). Variáveis `DB_*`
do job prevalecem sobre o `<env>` do `phpunit.xml`. Como no PostgreSQL nenhum teste pode ser pulado, teste
exclusivo de outro driver não pode usar `markTestSkipped` (use um double, como em `LedgerPartitionTest`).
O Clippy 1.85 tem lints que versões novas não têm (ex.: `format_collect`, `precedence`): valide com 1.85.

`docker/supervisord.conf` (caminhos em `/var/www/html`, usuário `www-data`): `laravel-octane`
(`docker/start-http.sh` em `127.0.0.1:8000`: Octane/FrankenPHP se `laravel/octane` estiver instalado,
senão `frankenphp php-server`, senão `php artisan serve`), `rust-edge-gateway` (`0.0.0.0:8080` →
`127.0.0.1:8000`, via `EDGE_LISTEN`/`EDGE_UPSTREAM`), `laravel-worker` (2 processos) e
`laravel-scheduler` (`schedule:work`). Os scripts usam `exec` para o supervisord sinalizar o processo final. Os programas
PHP definem `LOG_EXECUTION_CONTEXT` (`http`, `queue`, `scheduler`) para o campo `extra.execution` dos logs JSON.

## Docker

- `Dockerfile` multi-stage: `rust-builder` (`rust:1.85-slim`, `cargo build --release --offline` dos dois
  crates; por isso os crates declaram `rust-version = "1.85"` e não usam let chains) e `runtime`
  (`dunglas/frankenphp:php8.4`, Debian 13: `supervisor`, `pdo_pgsql`, `pcntl`, `ffi`, `redis`, `zip`, `bcmath`,
  `php.ini-production` e `ffi.enable=true`, para o motor Rust rodar também no worker HTTP). Os binários
  do estágio 1 vão para os caminhos padrão (`rust/*/target/release/`), sem mudar configuração.
- `docker/entrypoint.sh` gera `config:cache`/`route:cache`/`event:cache` na partida (dependem das
  variáveis do container; nunca no build) e executa o `CMD` (`supervisord`).
- `.dockerignore` exclui `.env`, `vendor`, `rust/*/target`, SQLite e caches: segredos não entram na imagem.
- `docker-compose.yml`: `app` (publica só a porta `8080` do gateway; `EDGE_PUBLIC_PORT` muda o lado do
  host), `postgres:16-alpine` e `redis:7-alpine` (AOF), com healthchecks, `depends_on: service_healthy`
  e volumes `postgres-data`/`redis-data`. Obrigatórias no `.env` do host: `APP_KEY`, `DB_PASSWORD`,
  `LEDGER_HMAC_KEYS`, `API_SIGNING_SECRET` (o compose falha sem elas). Migrations não rodam sozinhas:
  `docker compose exec app php artisan migrate --force`.
- Observabilidade (`profiles: ["observability"]`, fora do boot padrão; `docker compose --profile observability up -d`):
  `prometheus` (`prom/prometheus:v3.5.0`, `network_mode: "service:app"` para coletar `127.0.0.1:8080/edge/metrics` por
  loopback; config em `docker/observability/prometheus.yml`, scrape de 15s, volume `prometheus-data`, retenção
  `PROMETHEUS_RETENTION`; a 9090 fica só na rede interna) e `grafana` (`grafana/grafana:12.1.0`, `127.0.0.1:${GRAFANA_PORT:-3000}`,
  datasource provisionado em `docker/observability/grafana/provisioning/` apontando para `http://app:9090`, volume
  `grafana-data`, `GRAFANA_ADMIN_USER`/`GRAFANA_ADMIN_PASSWORD`). Sem `:?` nessas variáveis: o compose interpola o arquivo
  inteiro, mesmo sem o profile ativo.

## Instalação offline do PHPStan (Composer com 403 do GitHub)

Em ambientes cujo acesso ao GitHub é restrito, `composer install` pode falhar com
`Could not authenticate against github.com` porque os downloads via
`api.github.com/.../zipball` e `codeload.github.com` retornam 403, enquanto o `git clone` funciona.

1. Pacotes com fonte git (`larastan/larastan`, `iamcal/sql-parser`, `laravel/sanctum`):

   ```sh
   composer install --prefer-source
   ```

2. `phpstan/phpstan` só é distribuído como zip. Monte o zip a partir do commit travado no
   `composer.lock` e coloque-o no cache do Composer (a chave é o `sha1` da URL de dist do lock):

   ```sh
   REF=$(php -r '$l=json_decode(file_get_contents("composer.lock"),true); foreach($l["packages-dev"] as $p) if($p["name"]==="phpstan/phpstan") echo $p["dist"]["reference"];')
   TMP=$(mktemp -d) && git -C "$TMP" init -q && git -C "$TMP" remote add origin https://github.com/phpstan/phpstan.git
   git -C "$TMP" fetch -q --depth 1 origin "$REF"
   git -C "$TMP" archive --format=zip --prefix="phpstan-phpstan-${REF:0:7}/" -o "$TMP/phpstan.zip" FETCH_HEAD
   KEY=$(php -r "echo sha1('https://api.github.com/repos/phpstan/phpstan/zipball/$REF');")
   mkdir -p ~/.cache/composer/files/phpstan/phpstan && cp "$TMP/phpstan.zip" ~/.cache/composer/files/phpstan/phpstan/$KEY.zip
   ```

3. Rode `composer install --prefer-source` novamente. `composer.json` e `composer.lock` não mudam.
