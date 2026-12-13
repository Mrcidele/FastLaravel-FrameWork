// Teste de estresse financeiro (k6). Três cenários simultâneos:
//   wallet_reads  rajada de GET /api/v1/wallet
//   transfers     transferências concorrentes assinadas (por id, e-mail e telefone)
//   edge_flood    Idempotency-Key inválida em POST /api/v1/transfers: o edge_gateway responde 422/429
//                 sem tocar o PHP, com p(95) < 50ms
//
// Uso (contas criadas por `php artisan dev:load-fixtures --output=accounts.json`):
//   k6 run -e ACCOUNTS_FILE=/abs/accounts.json -e API_SIGNING_SECRET=... tests/load/k6_financial_stress.js
//
// Variáveis: BASE_URL (padrão http://127.0.0.1:8080), EDGE_URL (padrão BASE_URL; gateway do flood),
// DURATION (30s), READ_RATE (20/s), TRANSFER_RATE (4/s), FLOOD_RATE (100/s), MAX_AMOUNT (500 centavos).
// Os limites do Laravel (throttle por usuário) e da borda (EDGE_RATE_*) também geram 429: são contados à
// parte (rate_limited) e não reprovam o teste. Reprovam: 5xx, status inesperado e conservação de saldo.

import http from 'k6/http';
import crypto from 'k6/crypto';
import { check, fail, sleep } from 'k6';
import { Counter, Rate } from 'k6/metrics';

const BASE_URL = (__ENV.BASE_URL || 'http://127.0.0.1:8080').replace(/\/$/, '');
const EDGE_URL = (__ENV.EDGE_URL || BASE_URL).replace(/\/$/, '');
const SECRET = __ENV.API_SIGNING_SECRET || '';
const DURATION = __ENV.DURATION || '30s';
const MAX_AMOUNT = parseInt(__ENV.MAX_AMOUNT || '500', 10);
const TRANSFERS_PATH = '/api/v1/transfers';

if (!__ENV.ACCOUNTS_FILE) {
    throw new Error('Defina ACCOUNTS_FILE (saída de php artisan dev:load-fixtures).');
}
if (SECRET === '') {
    throw new Error('Defina API_SIGNING_SECRET.');
}

const ACCOUNTS = JSON.parse(open(__ENV.ACCOUNTS_FILE));
if (!Array.isArray(ACCOUNTS) || ACCOUNTS.length < 2) {
    throw new Error('ACCOUNTS_FILE precisa de pelo menos 2 contas.');
}

const unexpectedStatus = new Counter('unexpected_status');
const rateLimited = new Counter('rate_limited');
const transfersCompleted = new Counter('transfers_completed');
const insufficientFunds = new Counter('transfers_insufficient_funds');
const edgeRejected = new Rate('edge_fast_reject');

// 4xx esperados não contam em http_req_failed: só 5xx e erros de rede.
http.setResponseCallback(http.expectedStatuses({ min: 200, max: 299 }, 409, 422, 429));

export const options = {
    scenarios: {
        wallet_reads: {
            executor: 'constant-arrival-rate',
            exec: 'walletReads',
            rate: parseInt(__ENV.READ_RATE || '20', 10),
            timeUnit: '1s',
            duration: DURATION,
            preAllocatedVUs: 10,
            maxVUs: 50,
        },
        transfers: {
            executor: 'constant-arrival-rate',
            exec: 'transfers',
            rate: parseInt(__ENV.TRANSFER_RATE || '4', 10),
            timeUnit: '1s',
            duration: DURATION,
            preAllocatedVUs: 10,
            maxVUs: 50,
        },
        edge_flood: {
            executor: 'constant-arrival-rate',
            exec: 'edgeFlood',
            rate: parseInt(__ENV.FLOOD_RATE || '100', 10),
            timeUnit: '1s',
            duration: DURATION,
            preAllocatedVUs: 20,
            maxVUs: 100,
        },
    },
    thresholds: {
        'http_req_duration{scenario:edge_flood}': ['p(95)<50'],
        edge_fast_reject: ['rate==1'],
        http_req_failed: ['rate<0.01'],
        unexpected_status: ['count==0'],
        'checks{check:saldo total conservado}': ['rate==1'],
    },
};

function hex(bytes) {
    return Array.from(new Uint8Array(crypto.randomBytes(bytes)), (b) => b.toString(16).padStart(2, '0')).join('');
}

export function uuidv4() {
    const b = new Uint8Array(crypto.randomBytes(16));
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    const h = Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('');
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

function traceparent() {
    return `00-${hex(16)}-${hex(8)}-01`;
}

// X-Signature = hex(HMAC-SHA256("{ts}.{MÉTODO}.{path}.{corpo bruto}", API_SIGNING_SECRET)).
export function signedHeaders(method, path, body, token) {
    const ts = Math.floor(Date.now() / 1000).toString();
    return {
        Authorization: `Bearer ${token}`,
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'Idempotency-Key': uuidv4(),
        'X-Timestamp': ts,
        'X-Signature': crypto.hmac('sha256', SECRET, `${ts}.${method}.${path}.${body}`, 'hex'),
        traceparent: traceparent(),
    };
}

function pick(exceptIndex) {
    let i = Math.floor(Math.random() * ACCOUNTS.length);
    if (i === exceptIndex) {
        i = (i + 1) % ACCOUNTS.length;
    }
    return i;
}

function track(res, allowed) {
    if (res.status === 429) {
        rateLimited.add(1);
    } else if (!allowed.includes(res.status)) {
        unexpectedStatus.add(1, { status: String(res.status) });
    }
}

function walletOf(account) {
    return http.get(`${BASE_URL}/api/v1/wallet`, {
        headers: { Authorization: `Bearer ${account.token}`, Accept: 'application/json', traceparent: traceparent() },
        tags: { name: 'GET /api/v1/wallet' },
    });
}

function totalBalance() {
    let total = 0;
    for (const account of ACCOUNTS) {
        let res = walletOf(account);
        // O throttle do Laravel é por minuto: espera o Retry-After em vez de reprovar a auditoria.
        for (let attempt = 0; res.status === 429 && attempt < 3; attempt++) {
            sleep(parseInt(res.headers['Retry-After'] || '5', 10));
            res = walletOf(account);
        }
        if (res.status !== 200) {
            fail(`GET /api/v1/wallet do usuário ${account.user_id} respondeu ${res.status}`);
        }
        total += res.json('data.balance_cents');
    }
    return total;
}

export function setup() {
    return { initialTotal: totalBalance() };
}

export function walletReads() {
    const res = walletOf(ACCOUNTS[Math.floor(Math.random() * ACCOUNTS.length)]);
    track(res, [200]);
    check(res, { 'wallet 200|429': (r) => r.status === 200 || r.status === 429 });
}

export function transfers() {
    const from = Math.floor(Math.random() * ACCOUNTS.length);
    const to = ACCOUNTS[pick(from)];
    const amount = 1 + Math.floor(Math.random() * MAX_AMOUNT);
    const variant = Math.floor(Math.random() * 3);
    const recipient = variant === 0 ? { to_user_id: to.user_id } : { to_key: variant === 1 ? to.email.toUpperCase() : to.phone };
    const body = JSON.stringify({ ...recipient, amount_cents: amount, description: 'k6 stress' });

    const res = http.post(`${BASE_URL}${TRANSFERS_PATH}`, body, {
        headers: signedHeaders('POST', TRANSFERS_PATH, body, ACCOUNTS[from].token),
        tags: { name: 'POST /api/v1/transfers' },
    });

    track(res, [201, 422]);
    if (res.status === 201) {
        transfersCompleted.add(1);
    } else if (res.status === 422) {
        insufficientFunds.add(1);
    }
    check(res, {
        'transfer 201|422|429': (r) => [201, 422, 429].includes(r.status),
        '422 só por saldo ou limite': (r) => r.status !== 422 || /Saldo insuficiente|Valor acima do limite/.test(String(r.json('message'))),
    });
}

export function edgeFlood() {
    const account = ACCOUNTS[Math.floor(Math.random() * ACCOUNTS.length)];
    const res = http.post(`${EDGE_URL}${TRANSFERS_PATH}`, '{}', {
        headers: {
            Authorization: `Bearer ${account.token}`,
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'Idempotency-Key': 'not-a-uuid',
            traceparent: traceparent(),
        },
        tags: { name: 'POST /api/v1/transfers (chave inválida)' },
    });

    // 422 da borda traz a mensagem do gateway; 429 vem com Retry-After. Ambos sem chegar ao PHP.
    const fromEdge = (res.status === 422 && String(res.json('message')).includes('UUID v4 ou v7'))
        || (res.status === 429 && res.headers['Retry-After'] !== undefined);
    edgeRejected.add(fromEdge);
    track(res, [422]);
    check(res, { 'edge 422|429 com X-Trace-Id': (r) => fromEdge && r.headers['X-Trace-Id'] !== undefined });
}

export function teardown(data) {
    const finalTotal = totalBalance();
    check(finalTotal, { 'saldo total conservado': (t) => t === data.initialTotal });
    console.log(`saldo total: inicial=${data.initialTotal} final=${finalTotal}`);
}
