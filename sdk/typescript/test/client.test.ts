import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import {
    AuthenticationError,
    ConflictError,
    LedgerEdgeClient,
    LedgerEdgeError,
    RateLimitError,
    ServiceUnavailableError,
    TransportError,
    UnexpectedResponseError,
    ValidationError,
} from '../src/client.ts';

const SECRET = 'segredo-de-teste';
const UUID_V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

interface Sent {
    url: string;
    method: string;
    headers: Record<string, string>;
    body: string | null;
}

function fake(status: number, body: unknown, headers: Record<string, string> = {}) {
    const sent: Sent[] = [];
    const client = new LedgerEdgeClient({
        baseUrl: 'http://edge.test',
        token: '1|abc',
        signingSecret: SECRET,
        fetch: async (url, init) => {
            sent.push({
                url: String(url),
                method: init?.method ?? 'GET',
                headers: (init?.headers ?? {}) as Record<string, string>,
                body: typeof init?.body === 'string' ? init.body : null,
            });
            const text = typeof body === 'string' ? body : JSON.stringify(body);
            return new Response(text, { status, headers: { 'Content-Type': 'application/json', ...headers } });
        },
    });
    return { client, sent };
}

const transferData = {
    reference_id: '0193b6f2-7c1a-7d3e-9f00-1a2b3c4d5e6f',
    from_user_id: 1,
    to_key: 'bia@example.com',
    amount_cents: 1500,
    description: 'Aluguel',
    balance_after_cents: 8500,
    created_at: '2026-12-13T10:00:00+00:00',
};

test('escrita: Idempotency-Key v4, X-Timestamp, X-Signature verificável e traceparent novo', async () => {
    const { client, sent } = fake(201, { data: transferData }, { 'X-Trace-Id': 'a'.repeat(32) });

    const result = await client.transfer({ to_key: 'bia@example.com', amount_cents: 1500, description: 'Aluguel' });

    assert.equal(result.replayed, false);
    assert.equal(result.data.to_key, 'bia@example.com');
    assert.equal(result.traceId, 'a'.repeat(32));
    assert.match(result.idempotencyKey, UUID_V4);

    const [request] = sent;
    assert.ok(request);
    assert.equal(request.method, 'POST');
    assert.equal(request.headers['Idempotency-Key'], result.idempotencyKey);
    assert.equal(request.headers['Authorization'], 'Bearer 1|abc');
    assert.equal(request.headers['Content-Type'], 'application/json');
    assert.match(request.headers['traceparent'] ?? '', /^00-[0-9a-f]{32}-[0-9a-f]{16}-01$/);
    const ts = request.headers['X-Timestamp'] ?? '';
    assert.ok(Math.abs(Number(ts) - Date.now() / 1000) < 5);
    const expected = createHmac('sha256', SECRET).update(`${ts}.POST./api/v1/transfers.${request.body}`).digest('hex');
    assert.equal(request.headers['X-Signature'], expected);
});

test('reenvio com a mesma chave e 200 do servidor = replayed', async () => {
    const { client, sent } = fake(200, { data: transferData });
    const key = '7d6f4b1e-2f7a-4c3b-9a1d-5e6f7a8b9c0d';

    const result = await client.transfer({ to_user_id: 2, amount_cents: 1, description: 'x' }, { idempotencyKey: key });

    assert.equal(result.replayed, true);
    assert.equal(result.idempotencyKey, key);
    assert.equal(sent[0]?.headers['Idempotency-Key'], key);
    assert.equal(sent[0]?.body, '{"to_user_id":2,"amount_cents":1,"description":"x"}');
});

test('traceparent informado é propagado; inválido é substituído', async () => {
    const { client, sent } = fake(200, { data: { balance_cents: 1, currency: 'BRL' } });
    const parent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    await client.getWallet({ traceparent: parent });
    await client.getWallet({ traceparent: '00-' + '0'.repeat(32) + '-00f067aa0ba902b7-01' });

    assert.equal(sent[0]?.headers['traceparent'], parent);
    assert.notEqual(sent[1]?.headers['traceparent'], parent);
    assert.match(sent[1]?.headers['traceparent'] ?? '', /^00-(?!0{32})[0-9a-f]{32}-[0-9a-f]{16}-01$/);
});

test('leituras não são assinadas e o extrato monta a query', async () => {
    const page = { data: [], meta: { per_page: 25, next_cursor: null } };
    const { client, sent } = fake(200, page);

    const result = await client.listEntries({ type: 'debit', cursor: 'abc=' });

    assert.deepEqual(result.meta, page.meta);
    assert.equal(sent[0]?.url, 'http://edge.test/api/v1/wallet/entries?type=debit&cursor=abc%3D');
    assert.equal(sent[0]?.method, 'GET');
    assert.equal(sent[0]?.headers['X-Signature'], undefined);
    assert.equal(sent[0]?.headers['Idempotency-Key'], undefined);
    assert.equal(sent[0]?.body, null);
});

test('estorno assina "{}" no path com o referenceId; referenceId inválido nem sai', async () => {
    const { client, sent } = fake(201, {
        data: { reference_id: transferData.reference_id, refund_reference_id: transferData.reference_id, status: 'refunded', amount_cents: 1, balance_after_cents: 1, refunded_at: null },
    });

    const result = await client.refundTransfer(transferData.reference_id);

    assert.equal(result.data.status, 'refunded');
    assert.equal(sent[0]?.url, `http://edge.test/api/v1/transfers/${transferData.reference_id}/refund`);
    assert.equal(sent[0]?.body, '{}');
    await assert.rejects(client.refundTransfer('../wallet'), TypeError);
    assert.equal(sent.length, 1);
});

test('câmbio envia campos inteiros em ordem fixa e assinados; createWallet com 200 = replayed', async () => {
    const exchangeData = {
        reference_id: transferData.reference_id, from_currency: 'BRL', to_currency: 'USD', amount_cents: 10000, converted_cents: 1818,
        rate_micros: 181818, from_balance_after_cents: 0, to_balance_after_cents: 1818, exchanged_at: null,
    };
    const { client, sent } = fake(201, { data: exchangeData });

    const result = await client.exchangeCurrency({ rate_micros: 181818, amount_cents: 10000, to_currency: 'USD', from_currency: 'BRL' });

    assert.equal(result.data.converted_cents, 1818);
    assert.equal(sent[0]?.url, 'http://edge.test/api/v1/wallets/exchange');
    assert.equal(sent[0]?.body, '{"from_currency":"BRL","to_currency":"USD","amount_cents":10000,"rate_micros":181818}');
    const ts = sent[0]?.headers['X-Timestamp'] ?? '';
    const expected = createHmac('sha256', SECRET).update(`${ts}.POST./api/v1/wallets/exchange.${sent[0]?.body}`).digest('hex');
    assert.equal(sent[0]?.headers['X-Signature'], expected);
    await assert.rejects(client.exchangeCurrency({ from_currency: 'BRL', to_currency: 'USD', amount_cents: 1, rate_micros: 0.5 }), TypeError);
    assert.equal(sent.length, 1);

    const wallet = fake(200, { data: { balance_cents: 0, currency: 'USD' } });
    const opened = await wallet.client.createWallet('USD');
    assert.equal(opened.replayed, true);
    assert.equal(wallet.sent[0]?.body, '{"currency":"USD"}');
});

test('shardWallet assina { shards } no path da carteira; ids inválidos nem saem', async () => {
    const shardsData = {
        wallet_id: 7, user_id: 3, currency: 'BRL', balance_cents: 0, consolidated_balance_cents: 0, created_shards: 8,
        shards: [{ wallet_id: 8, shard_index: 1, balance_cents: 0 }],
    };
    const { client, sent } = fake(201, { data: shardsData });

    const result = await client.shardWallet(7);

    assert.equal(result.replayed, false);
    assert.equal(result.data.created_shards, 8);
    assert.equal(sent[0]?.url, 'http://edge.test/api/v1/ops/wallets/7/shard');
    assert.equal(sent[0]?.body, '{"shards":8}');
    await assert.rejects(client.shardWallet(0), TypeError);
    await assert.rejects(client.shardWallet(7, 1.5), TypeError);
    assert.equal(sent.length, 1);
});

test('updateLimits assina PUT só com os campos informados; vazio ou negativo nem sai', async () => {
    const limitsData = {
        daily_limit_cents: 300000, nightly_limit_cents: 100000, single_tx_limit_cents: 200000,
        pending: { daily_limit_cents: null, nightly_limit_cents: null, single_tx_limit_cents: 900000, effective_at: '2026-12-14T10:00:00+00:00' },
    };
    const { client, sent } = fake(200, { data: limitsData });

    const limits = await client.updateLimits({ daily_limit_cents: 300000, single_tx_limit_cents: 900000 });

    assert.equal(limits.pending.single_tx_limit_cents, 900000);
    assert.equal(sent[0]?.method, 'PUT');
    assert.equal(sent[0]?.url, 'http://edge.test/api/v1/wallet/limits');
    const body = '{"daily_limit_cents":300000,"single_tx_limit_cents":900000}';
    assert.equal(sent[0]?.body, body);
    const ts = sent[0]?.headers['X-Timestamp'];
    const expected = createHmac('sha256', SECRET).update(`${ts}.PUT./api/v1/wallet/limits.${body}`).digest('hex');
    assert.equal(sent[0]?.headers['X-Signature'], expected);
    await assert.rejects(client.updateLimits({}), TypeError);
    await assert.rejects(client.updateLimits({ daily_limit_cents: -1 }), TypeError);
    assert.equal(sent.length, 1);
});

test('agendamentos: POST e DELETE assinados, listagem sem assinatura', async () => {
    const scheduleData = {
        id: '0193b6f2-7c1a-7d3e-9f00-1a2b3c4d5e6f', to_user_id: 2, amount_cents: 1500, currency: 'BRL', recurrence: 'weekly',
        next_run_at: '2027-01-15T12:00:00+00:00', status: 'scheduled', last_error: null, created_at: '2026-12-13T10:00:00+00:00',
    };
    const { client, sent } = fake(201, { data: scheduleData });

    const schedule = await client.scheduleTransfer({
        to_user_id: 2, amount_cents: 1500, recurrence: 'weekly', next_run_at: new Date('2027-01-15T09:00:00.250-03:00'),
    });
    assert.equal(schedule.status, 'scheduled');
    const body = '{"to_user_id":2,"amount_cents":1500,"recurrence":"weekly","next_run_at":"2027-01-15T12:00:00Z"}';
    assert.equal(sent[0]?.body, body);
    const ts = sent[0]?.headers['X-Timestamp'];
    assert.equal(sent[0]?.headers['X-Signature'], createHmac('sha256', SECRET).update(`${ts}.POST./api/v1/transfers/scheduled.${body}`).digest('hex'));

    await client.cancelScheduledTransfer(scheduleData.id);
    assert.equal(sent[1]?.method, 'DELETE');
    assert.equal(sent[1]?.url, `http://edge.test/api/v1/transfers/scheduled/${scheduleData.id}`);
    assert.equal(sent[1]?.body, '{}');
    const ts2 = sent[1]?.headers['X-Timestamp'];
    assert.equal(sent[1]?.headers['X-Signature'], createHmac('sha256', SECRET).update(`${ts2}.DELETE./api/v1/transfers/scheduled/${scheduleData.id}.{}`).digest('hex'));

    await assert.rejects(client.cancelScheduledTransfer('nao-uuid'), TypeError);
    await assert.rejects(client.scheduleTransfer({ to_user_id: 2, amount_cents: 1, recurrence: 'daily' as 'once', next_run_at: new Date() }), TypeError);
    assert.equal(sent.length, 2);

    const list = fake(200, { data: [scheduleData], meta: { per_page: 25, next_cursor: null } });
    const page = await list.client.listScheduledTransfers({ cursor: 'abc' });
    assert.equal(page.data[0]?.id, scheduleData.id);
    assert.equal(list.sent[0]?.url, 'http://edge.test/api/v1/transfers/scheduled?cursor=abc');
    assert.equal(list.sent[0]?.headers['X-Signature'], undefined);
});

test('erros tipados por status', async () => {
    const cases: Array<[number, Record<string, string>, unknown, typeof LedgerEdgeError]> = [
        [401, {}, { message: 'Assinatura inválida.' }, AuthenticationError],
        [409, {}, { message: 'Idempotency-Key já utilizada com outros dados.' }, ConflictError],
        [422, {}, { message: 'Dados inválidos.', errors: { to_key: ['Chave inválida.'] } }, ValidationError],
        [429, { 'Retry-After': '7' }, { message: 'Too Many Attempts.' }, RateLimitError],
        [503, { 'Retry-After': '15', 'X-Request-Id': 'r-1' }, { message: 'Indisponível.' }, ServiceUnavailableError],
        [403, {}, { message: 'Proibido.' }, LedgerEdgeError],
    ];

    for (const [status, headers, body, type] of cases) {
        const { client } = fake(status, body, { 'X-Trace-Id': 'b'.repeat(32), ...headers });
        const error = await client.transfer({ to_user_id: 2, amount_cents: 1, description: 'x' }).catch((e: unknown) => e);

        assert.ok(error instanceof type, `${status} → ${type.name}`);
        assert.equal(error.constructor, type);
        assert.equal(error.status, status);
        assert.equal(error.traceId, 'b'.repeat(32));
        if (status === 422) assert.deepEqual(error.errors, { to_key: ['Chave inválida.'] });
        if (status === 429) assert.equal(error.retryAfter, 7);
        if (status === 503) {
            assert.equal(error.retryAfter, 15);
            assert.equal(error.requestId, 'r-1');
        }
    }
});

test('saúde degradada (503) volta como dado; falha de rede e resposta fora do contrato', async () => {
    const health = {
        status: 'degraded',
        ledger_engine: { rust_ffi_loaded: false, engine: 'php', hmac_key_version: null },
        outbox: { pending: 0, failed: 2 },
        database: { connection: 'pgsql', read_write_split: true, write: { ok: true, latency_ms: 0.4 }, read: { ok: false, latency_ms: null } },
        checked_at: '2026-12-13T10:00:00+00:00',
    };
    assert.equal((await fake(503, { data: health }).client.getOpsHealth()).status, 'degraded');
    await assert.rejects(fake(503, { message: 'Circuito aberto.' }).client.getOpsHealth(), ServiceUnavailableError);
    await assert.rejects(fake(200, '<html>').client.getWallet(), UnexpectedResponseError);

    const offline = new LedgerEdgeClient({
        baseUrl: 'http://edge.test',
        token: 't',
        signingSecret: SECRET,
        fetch: async () => {
            throw new TypeError('fetch failed');
        },
    });
    const error = await offline.getWallet().catch((e: unknown) => e);
    assert.ok(error instanceof TransportError);
    assert.equal(error.status, 0);

    assert.throws(() => new LedgerEdgeClient({ baseUrl: 'http://x', token: 't', signingSecret: '' }), TypeError);
});
