/**
 * Cliente TypeScript da API FastLaravel-FrameWork (/api/v1, contrato em docs/openapi.yaml).
 *
 * Zero dependências: `fetch` e Web Crypto (`globalThis.crypto`) nativos do Node 20+ e dos runtimes modernos.
 * Toda escrita sai com Idempotency-Key (UUIDv4, ou a informada para reenvios), X-Timestamp, X-Signature e
 * traceparent W3C (o informado é propagado; senão um trace novo). O corpo é serializado uma única vez e enviado
 * exatamente como foi assinado. Use só no servidor: o segredo de assinatura não pode ir para o navegador.
 */

// ---------------------------------------------------------------------------------------------------------------
// Tipos do contrato (nomes de campo iguais aos do JSON da API)

export type EntryType = 'credit' | 'debit';

/** Moedas em que o usuário pode abrir carteira (uma por moeda). */
export type SupportedCurrency = 'BRL' | 'USD' | 'EUR';

export interface Wallet {
    balance_cents: number;
    currency: string;
}

export interface LedgerEntry {
    reference_id: string;
    type: EntryType;
    amount_cents: number;
    balance_after_cents: number;
    description: string | null;
    created_at: string | null;
}

export interface LedgerEntryPage {
    data: LedgerEntry[];
    links?: { first: string | null; last: string | null; prev: string | null; next: string | null };
    meta: { path?: string; per_page: number; next_cursor: string | null; prev_cursor?: string | null };
}

/** Destino por id ou por chave (e-mail ou telefone, normalizados pelo servidor), nunca os dois. */
export type TransferInput =
    | { to_user_id: number; to_key?: never; amount_cents: number; description: string }
    | { to_key: string; to_user_id?: never; amount_cents: number; description: string };

export interface Transfer {
    reference_id: string;
    from_user_id: number;
    /** Presente quando o destino foi informado por id. */
    to_user_id?: number;
    /** Presente quando o destino foi informado por chave (valor normalizado). */
    to_key?: string;
    amount_cents: number;
    description: string;
    /** Saldo do remetente após o débito. */
    balance_after_cents: number;
    created_at: string | null;
}

export interface Refund {
    reference_id: string;
    refund_reference_id: string;
    status: 'refunded';
    amount_cents: number;
    balance_after_cents: number;
    refunded_at: string | null;
}

export interface WithdrawalInput {
    amount_cents: number;
    /** Chave Pix ou conta de destino. */
    destination: string;
}

export interface Withdrawal {
    reference_id: string;
    amount_cents: number;
    currency: string;
    status: 'pending';
    balance_after_cents: number;
    requested_at: string | null;
}

export interface ExchangeInput {
    from_currency: SupportedCurrency;
    to_currency: SupportedCurrency;
    amount_cents: number;
    /** Taxa × 1.000.000 (inteiro): 0,181818 → 181818. */
    rate_micros: number;
}

export interface Exchange {
    reference_id: string;
    from_currency: SupportedCurrency;
    to_currency: SupportedCurrency;
    amount_cents: number;
    /** ⌊amount_cents × rate_micros / 1.000.000⌋, calculado pelo servidor. */
    converted_cents: number;
    rate_micros: number;
    from_balance_after_cents: number;
    to_balance_after_cents: number;
    exchanged_at: string | null;
}

export interface WalletShards {
    wallet_id: number;
    user_id: number;
    currency: string;
    /** Saldo da carteira principal sozinha. */
    balance_cents: number;
    /** Principal + shards. */
    consolidated_balance_cents: number;
    created_shards: number;
    shards: Array<{ wallet_id: number; shard_index: number; balance_cents: number }>;
}

export type TransferRecurrence = 'once' | 'weekly' | 'monthly';

export interface ScheduledTransferInput {
    to_user_id: number;
    amount_cents: number;
    recurrence: TransferRecurrence;
    /** Primeira execução, no futuro (enviada em UTC, ISO 8601). */
    next_run_at: Date;
}

export interface ScheduledTransfer {
    id: string;
    to_user_id: number | null;
    amount_cents: number;
    currency: string;
    recurrence: TransferRecurrence;
    next_run_at: string;
    status: 'scheduled' | 'completed' | 'cancelled';
    last_error: string | null;
    created_at: string | null;
}

export interface ScheduledTransferPage {
    data: ScheduledTransfer[];
    meta: { per_page: number; next_cursor: string | null; prev_cursor?: string | null; path?: string };
}

/** Campo ausente = limite não alterado. Redução vale na hora; aumento só após 24h. */
export interface LimitsInput {
    daily_limit_cents?: number;
    nightly_limit_cents?: number;
    single_tx_limit_cents?: number;
}

export interface AccountLimits {
    daily_limit_cents: number;
    nightly_limit_cents: number;
    single_tx_limit_cents: number;
    pending: {
        daily_limit_cents: number | null;
        nightly_limit_cents: number | null;
        single_tx_limit_cents: number | null;
        effective_at: string | null;
    };
}

export interface DatabaseConnectionStatus {
    ok: boolean;
    latency_ms: number | null;
}

export interface OpsHealth {
    status: 'ok' | 'degraded';
    ledger_engine: { rust_ffi_loaded: boolean; engine: 'rust-ffi' | 'php'; hmac_key_version: number | null };
    outbox: { pending: number; failed: number };
    database: { connection: string; read_write_split: boolean; write: DatabaseConnectionStatus; read: DatabaseConnectionStatus };
    checked_at: string;
}

export interface WriteResult<T> {
    data: T;
    /** true = HTTP 200: a mesma Idempotency-Key já tinha sido usada com o mesmo payload (resultado original). */
    replayed: boolean;
    idempotencyKey: string;
    traceId: string | null;
}

export interface ClientOptions {
    /** Origem do edge_gateway, ex.: http://127.0.0.1:8080 */
    baseUrl: string;
    /** Token Sanctum (Authorization: Bearer). */
    token: string;
    /** API_SIGNING_SECRET do servidor. */
    signingSecret: string;
    fetch?: typeof fetch;
    /** Padrão 10000. */
    timeoutMs?: number;
    /** Relógio em milissegundos (padrão Date.now); útil em testes. */
    now?: () => number;
}

export interface CallOptions {
    /** traceparent W3C a propagar; inválido ou ausente inicia um trace novo. */
    traceparent?: string;
    signal?: AbortSignal;
}

export interface WriteOptions extends CallOptions {
    /** Reenvio seguro: reutilize a chave de uma tentativa anterior. */
    idempotencyKey?: string;
}

// ---------------------------------------------------------------------------------------------------------------
// Erros tipados

export interface ErrorDetails {
    status: number;
    errors?: Record<string, string[]>;
    traceId?: string | null;
    requestId?: string | null;
    retryAfter?: number | null;
    cause?: unknown;
}

/** Erro da API ou da borda. Subclasses para 401, 409, 422, 429 e 503; os demais (403, 404, 5xx) usam esta. */
export class LedgerEdgeError extends Error {
    readonly status: number;
    readonly errors: Record<string, string[]>;
    readonly traceId: string | null;
    readonly requestId: string | null;
    /** Segundos do header Retry-After (429/503). */
    readonly retryAfter: number | null;

    constructor(message: string, details: ErrorDetails) {
        super(message, details.cause === undefined ? undefined : { cause: details.cause });
        this.name = new.target.name;
        this.status = details.status;
        this.errors = details.errors ?? {};
        this.traceId = details.traceId ?? null;
        this.requestId = details.requestId ?? null;
        this.retryAfter = details.retryAfter ?? null;
    }
}

/** Token ausente/inválido ou assinatura ausente, expirada ou inválida. */
export class AuthenticationError extends LedgerEdgeError {}
/** Idempotency-Key reutilizada com outros dados, requisição idêntica em voo ou transição de status inválida. */
export class ConflictError extends LedgerEdgeError {}
/** Dados inválidos ou regra de negócio violada (saldo insuficiente, chave de destino inválida). */
export class ValidationError extends LedgerEdgeError {}
/** Rate limit da borda ou do Laravel. */
export class RateLimitError extends LedgerEdgeError {}
/** Circuit breaker aberto ou serviço indisponível. */
export class ServiceUnavailableError extends LedgerEdgeError {}
/** Falha de rede, timeout ou cancelamento antes de haver resposta (status 0). */
export class TransportError extends LedgerEdgeError {}
/** Resposta fora do formato do contrato. */
export class UnexpectedResponseError extends LedgerEdgeError {}

// ---------------------------------------------------------------------------------------------------------------
// Assinatura e identificadores

const encoder = new TextEncoder();

function toHex(bytes: Uint8Array): string {
    let out = '';
    for (const byte of bytes) {
        out += byte.toString(16).padStart(2, '0');
    }
    return out;
}

/**
 * hex(HMAC-SHA256("{timestamp}.{MÉTODO}.{path}.{corpo bruto}", segredo)), igual ao VerifyPayloadSignatureMiddleware.
 * `path` sem query string; o corpo é assinado em UTF-8, byte a byte como enviado.
 */
export async function signPayload(secret: string, timestamp: number, method: string, path: string, rawBody: string): Promise<string> {
    const key = await globalThis.crypto.subtle.importKey('raw', encoder.encode(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
    const message = encoder.encode(`${timestamp}.${method.toUpperCase()}.${path}.${rawBody}`);

    return toHex(new Uint8Array(await globalThis.crypto.subtle.sign('HMAC', key, message)));
}

export function uuidV4(): string {
    const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = ((bytes[6] ?? 0) & 0x0f) | 0x40;
    bytes[8] = ((bytes[8] ?? 0) & 0x3f) | 0x80;
    const h = toHex(bytes);

    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

const TRACEPARENT = /^[0-9a-f]{2}-(?!0{32})[0-9a-f]{32}-(?!0{16})[0-9a-f]{16}-[0-9a-f]{2}$/;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export function newTraceparent(): string {
    const random = (length: number): string => toHex(globalThis.crypto.getRandomValues(new Uint8Array(length)));

    return `00-${random(16)}-${random(8)}-01`;
}

// ---------------------------------------------------------------------------------------------------------------
// Cliente

type JsonBody = Record<string, unknown>;

export class LedgerEdgeClient {
    readonly #baseUrl: string;
    readonly #token: string;
    readonly #secret: string;
    readonly #fetch: typeof fetch;
    readonly #timeoutMs: number;
    readonly #now: () => number;

    constructor(options: ClientOptions) {
        if (options.signingSecret === '') {
            throw new TypeError('signingSecret vazio: o servidor recusaria toda escrita com 401.');
        }
        this.#baseUrl = options.baseUrl.replace(/\/+$/, '');
        this.#token = options.token;
        this.#secret = options.signingSecret;
        this.#fetch = options.fetch ?? globalThis.fetch.bind(globalThis);
        this.#timeoutMs = options.timeoutMs ?? 10_000;
        this.#now = options.now ?? Date.now;
    }

    async getWallet(options: CallOptions = {}): Promise<Wallet> {
        return data<Wallet>(await this.#send('GET', '/api/v1/wallet', null, null, options));
    }

    async listEntries(params: { type?: EntryType; cursor?: string } = {}, options: CallOptions = {}): Promise<LedgerEntryPage> {
        const query = new URLSearchParams();
        if (params.type !== undefined) query.set('type', params.type);
        if (params.cursor !== undefined) query.set('cursor', params.cursor);
        const suffix = query.size > 0 ? `?${query.toString()}` : '';
        const { body } = await this.#send('GET', `/api/v1/wallet/entries${suffix}`, null, null, options);
        if (!Array.isArray(body['data']) || typeof body['meta'] !== 'object' || body['meta'] === null) {
            throw new UnexpectedResponseError('Extrato sem "data"/"meta".', { status: 0 });
        }

        return body as unknown as LedgerEntryPage;
    }

    async transfer(input: TransferInput, options: WriteOptions = {}): Promise<WriteResult<Transfer>> {
        // Ordem e campos fixos: o corpo enviado é exatamente o assinado, sem propriedades extras do chamador.
        const recipient = input.to_key !== undefined ? { to_key: input.to_key } : { to_user_id: input.to_user_id };

        return this.#write<Transfer>('/api/v1/transfers', { ...recipient, amount_cents: input.amount_cents, description: input.description }, options);
    }

    async refundTransfer(referenceId: string, options: WriteOptions = {}): Promise<WriteResult<Refund>> {
        if (!UUID.test(referenceId)) {
            throw new TypeError('referenceId deve ser um UUID.');
        }

        return this.#write<Refund>(`/api/v1/transfers/${referenceId}/refund`, {}, options);
    }

    /** Agenda uma transferência (201). Saldo e limites só são verificados quando o agendamento vence. */
    async scheduleTransfer(input: ScheduledTransferInput, options: CallOptions = {}): Promise<ScheduledTransfer> {
        if (!Number.isSafeInteger(input.to_user_id) || input.to_user_id < 1 || !Number.isSafeInteger(input.amount_cents) || input.amount_cents < 1) {
            throw new TypeError('to_user_id e amount_cents devem ser inteiros >= 1.');
        }
        if (!['once', 'weekly', 'monthly'].includes(input.recurrence) || Number.isNaN(input.next_run_at.getTime())) {
            throw new TypeError('recurrence deve ser once, weekly ou monthly e next_run_at uma data válida.');
        }
        const payload: JsonBody = {
            to_user_id: input.to_user_id,
            amount_cents: input.amount_cents,
            recurrence: input.recurrence,
            next_run_at: input.next_run_at.toISOString().replace(/\.\d{3}Z$/, 'Z'),
        };

        return data<ScheduledTransfer>(await this.#send('POST', '/api/v1/transfers/scheduled', payload, uuidV4(), options));
    }

    async listScheduledTransfers(params: { cursor?: string } = {}, options: CallOptions = {}): Promise<ScheduledTransferPage> {
        const suffix = params.cursor === undefined ? '' : `?${new URLSearchParams({ cursor: params.cursor }).toString()}`;
        const { body } = await this.#send('GET', `/api/v1/transfers/scheduled${suffix}`, null, null, options);
        if (!Array.isArray(body['data']) || typeof body['meta'] !== 'object' || body['meta'] === null) {
            throw new UnexpectedResponseError('Agendamentos sem "data"/"meta".', { status: 0 });
        }

        return body as unknown as ScheduledTransferPage;
    }

    /** DELETE assinado sobre "{}". Já cancelado volta inalterado; concluído → ConflictError. */
    async cancelScheduledTransfer(scheduleId: string, options: CallOptions = {}): Promise<ScheduledTransfer> {
        if (!UUID.test(scheduleId)) {
            throw new TypeError('scheduleId deve ser um UUID.');
        }

        return data<ScheduledTransfer>(await this.#send('DELETE', `/api/v1/transfers/scheduled/${scheduleId}`, {}, uuidV4(), options));
    }

    async requestWithdrawal(input: WithdrawalInput, options: WriteOptions = {}): Promise<WriteResult<Withdrawal>> {
        return this.#write<Withdrawal>('/api/v1/withdrawals', { amount_cents: input.amount_cents, destination: input.destination }, options);
    }

    /** Abre a carteira na moeda; se o usuário já a tem, devolve a existente com `replayed = true` (HTTP 200). */
    async createWallet(currency: SupportedCurrency, options: WriteOptions = {}): Promise<WriteResult<Wallet>> {
        return this.#write<Wallet>('/api/v1/wallets', { currency }, options);
    }

    async exchangeCurrency(input: ExchangeInput, options: WriteOptions = {}): Promise<WriteResult<Exchange>> {
        if (!Number.isSafeInteger(input.amount_cents) || !Number.isSafeInteger(input.rate_micros)) {
            throw new TypeError('amount_cents e rate_micros devem ser inteiros.');
        }

        return this.#write<Exchange>('/api/v1/wallets/exchange', {
            from_currency: input.from_currency,
            to_currency: input.to_currency,
            amount_cents: input.amount_cents,
            rate_micros: input.rate_micros,
        }, options);
    }

    /** PUT assinado; aumento volta em `pending` até `effective_at` (carência de 24h). */
    async updateLimits(input: LimitsInput, options: CallOptions = {}): Promise<AccountLimits> {
        const payload: JsonBody = {};
        for (const field of ['daily_limit_cents', 'nightly_limit_cents', 'single_tx_limit_cents'] as const) {
            const value = input[field];
            if (value === undefined) continue;
            if (!Number.isSafeInteger(value) || value < 0) {
                throw new TypeError(`${field} deve ser um inteiro >= 0.`);
            }
            payload[field] = value;
        }
        if (Object.keys(payload).length === 0) {
            throw new TypeError('Informe ao menos um limite.');
        }

        return data<AccountLimits>(await this.#send('PUT', '/api/v1/wallet/limits', payload, uuidV4(), options));
    }

    /** Administrativo (token com is_admin): divide a carteira em até `shards` sub-carteiras; 200 = já existiam. */
    async shardWallet(walletId: number, shards = 8, options: WriteOptions = {}): Promise<WriteResult<WalletShards>> {
        if (!Number.isSafeInteger(walletId) || walletId < 1 || !Number.isSafeInteger(shards) || shards < 1) {
            throw new TypeError('walletId e shards devem ser inteiros >= 1.');
        }

        return this.#write<WalletShards>(`/api/v1/ops/wallets/${walletId}/shard`, { shards }, options);
    }

    /** 503 com corpo de saúde não lança: devolve OpsHealth com status "degraded". */
    async getOpsHealth(options: CallOptions = {}): Promise<OpsHealth> {
        return data<OpsHealth>(await this.#send('GET', '/api/v1/ops/health', null, null, options, true));
    }

    async #write<T>(path: string, payload: JsonBody, options: WriteOptions): Promise<WriteResult<T>> {
        const idempotencyKey = options.idempotencyKey ?? uuidV4();
        const response = await this.#send('POST', path, payload, idempotencyKey, options);

        return { data: data<T>(response), replayed: response.status === 200, idempotencyKey, traceId: response.traceId };
    }

    async #send(
        method: 'GET' | 'POST' | 'PUT' | 'DELETE',
        pathAndQuery: string,
        payload: JsonBody | null,
        idempotencyKey: string | null,
        options: CallOptions,
        acceptDegraded = false,
    ): Promise<ParsedResponse> {
        const url = `${this.#baseUrl}${pathAndQuery}`;
        const headers: Record<string, string> = {
            Accept: 'application/json',
            Authorization: `Bearer ${this.#token}`,
            traceparent: options.traceparent !== undefined && TRACEPARENT.test(options.traceparent) ? options.traceparent : newTraceparent(),
        };
        let body: string | undefined;

        if (payload !== null) {
            body = JSON.stringify(payload);
            const timestamp = Math.floor(this.#now() / 1000);
            headers['Content-Type'] = 'application/json';
            headers['Idempotency-Key'] = idempotencyKey ?? uuidV4();
            headers['X-Timestamp'] = String(timestamp);
            // Assina o path sem query string, como getPathInfo() no servidor.
            headers['X-Signature'] = await signPayload(this.#secret, timestamp, method, new URL(url).pathname, body);
        }

        const timeout = AbortSignal.timeout(this.#timeoutMs);
        const signal = options.signal === undefined ? timeout : AbortSignal.any([timeout, options.signal]);
        let response: Response;
        try {
            response = await this.#fetch(url, { method, headers, body: body ?? null, signal, redirect: 'manual' });
        } catch (cause) {
            throw new TransportError(cause instanceof Error ? cause.message : 'Falha de rede.', { status: 0, cause });
        }

        const parsed = await parse(response);
        if ((response.status >= 200 && response.status < 300) || (acceptDegraded && response.status === 503 && isObject(parsed.body['data']))) {
            return parsed;
        }

        throw toError(response, parsed);
    }
}

// ---------------------------------------------------------------------------------------------------------------
// Respostas

interface ParsedResponse {
    status: number;
    body: JsonBody;
    traceId: string | null;
}

function isObject(value: unknown): value is JsonBody {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

async function parse(response: Response): Promise<ParsedResponse> {
    const text = await response.text();
    let body: unknown = {};
    if (text !== '') {
        try {
            body = JSON.parse(text);
        } catch {
            body = {};
        }
    }

    return { status: response.status, body: isObject(body) ? body : {}, traceId: response.headers.get('X-Trace-Id') };
}

function data<T>(response: ParsedResponse): T {
    const value = response.body['data'];
    if (!isObject(value)) {
        throw new UnexpectedResponseError('Resposta sem "data".', { status: response.status, traceId: response.traceId });
    }

    return value as T;
}

function toError(response: Response, parsed: ParsedResponse): LedgerEdgeError {
    const message = typeof parsed.body['message'] === 'string' ? parsed.body['message'] : `HTTP ${response.status}`;
    const errors: Record<string, string[]> = {};
    if (isObject(parsed.body['errors'])) {
        for (const [field, messages] of Object.entries(parsed.body['errors'])) {
            if (Array.isArray(messages)) {
                errors[field] = messages.filter((m): m is string => typeof m === 'string');
            }
        }
    }
    const retryHeader = response.headers.get('Retry-After');
    const details: ErrorDetails = {
        status: response.status,
        errors,
        traceId: parsed.traceId,
        requestId: response.headers.get('X-Request-Id'),
        retryAfter: retryHeader !== null && /^\d+$/.test(retryHeader) ? Number(retryHeader) : null,
    };

    switch (response.status) {
        case 401:
            return new AuthenticationError(message, details);
        case 409:
            return new ConflictError(message, details);
        case 422:
            return new ValidationError(message, details);
        case 429:
            return new RateLimitError(message, details);
        case 503:
            return new ServiceUnavailableError(message, details);
        default:
            return new LedgerEdgeError(message, details);
    }
}
