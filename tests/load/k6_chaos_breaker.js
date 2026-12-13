// Caos no circuit breaker do edge_gateway (k6): Closed → Open (503 + Retry-After) → Half-Open → Closed.
//
// Precisa de um gateway apontado para o upstream de caos (tests/load/chaos-upstream.php), que o
// scripts/load-smoke.sh sobe automaticamente. À mão:
//   CHAOS_STATE_DIR=/tmp/chaos php -S 127.0.0.1:18090 tests/load/chaos-upstream.php
//   EDGE_LISTEN=127.0.0.1:18082 EDGE_UPSTREAM=127.0.0.1:18090 EDGE_CB_FAILURE_THRESHOLD=3 \
//     EDGE_CB_MIN_REQUESTS=100 EDGE_CB_OPEN_MS=2000 rust/edge_gateway/target/release/edge_gateway
//   k6 run tests/load/k6_chaos_breaker.js
//
// Variáveis: GATEWAY_URL (http://127.0.0.1:18082), CONTROL_URL (http://127.0.0.1:18090, acesso direto ao
// upstream de caos, sem passar pela borda), FAILURE_THRESHOLD (3) e OPEN_MS (2000), iguais aos do gateway.

import http from 'k6/http';
import { check, fail, sleep } from 'k6';

const GATEWAY_URL = (__ENV.GATEWAY_URL || 'http://127.0.0.1:18082').replace(/\/$/, '');
const CONTROL_URL = (__ENV.CONTROL_URL || 'http://127.0.0.1:18090').replace(/\/$/, '');
const FAILURE_THRESHOLD = parseInt(__ENV.FAILURE_THRESHOLD || '3', 10);
const OPEN_MS = parseInt(__ENV.OPEN_MS || '2000', 10);

// 500 do upstream e 503 da borda fazem parte do roteiro: não contam como falha de requisição.
http.setResponseCallback(http.expectedStatuses({ min: 200, max: 299 }, 500, 503));

export const options = {
    scenarios: {
        breaker: { executor: 'shared-iterations', vus: 1, iterations: 1, maxDuration: '1m' },
    },
    thresholds: {
        checks: ['rate==1'],
    },
};

function setMode(mode) {
    const res = http.post(`${CONTROL_URL}/__chaos/mode`, mode, { tags: { name: 'chaos control' } });
    if (res.status !== 200) {
        fail(`upstream de caos recusou o modo ${mode}: ${res.status}`);
    }
}

function upstreamHits() {
    return http.get(`${CONTROL_URL}/__chaos/mode`, { tags: { name: 'chaos control' } }).json('hits');
}

function probe() {
    return http.get(`${GATEWAY_URL}/api/v1/chaos-probe`, { tags: { name: 'GET via gateway' } });
}

export default function () {
    // 1. Closed: o tráfego chega ao upstream.
    setMode('up');
    check(probe(), { 'closed: 200 do upstream': (r) => r.status === 200 });

    // 2. Upstream indisponível: as falhas passam (500) até o limiar abrir o circuito.
    setMode('down');
    for (let i = 0; i < FAILURE_THRESHOLD; i++) {
        check(probe(), { 'closed: 500 repassado': (r) => r.status === 500 });
    }

    // 3. Open: 503 imediato com Retry-After, sem tocar o upstream.
    const open = probe();
    check(open, {
        'open: 503': (r) => r.status === 503,
        'open: Retry-After': (r) => parseInt(r.headers['Retry-After'] || '0', 10) >= 1,
        'open: X-Trace-Id': (r) => r.headers['X-Trace-Id'] !== undefined,
    });
    check(upstreamHits(), { 'open: upstream não recebeu a requisição': (hits) => hits === FAILURE_THRESHOLD });

    // 4. Half-Open: com o upstream lento, só uma sonda passa; as concorrentes recebem 503.
    setMode('slow');
    sleep(OPEN_MS / 1000 + 0.3);
    const batch = http.batch(Array.from({ length: 5 }, () => ['GET', `${GATEWAY_URL}/api/v1/chaos-probe`]));
    const statuses = batch.map((r) => r.status).sort();
    check(statuses, {
        'half-open: uma única sonda (200) e o resto 503': (s) => s.filter((x) => x === 200).length === 1
            && s.filter((x) => x === 503).length === 4,
    });
    check(upstreamHits(), { 'half-open: upstream recebeu só a sonda': (hits) => hits === 1 });

    // 5. Sonda bem-sucedida fechou o circuito: o tráfego volta ao normal.
    setMode('up');
    for (let i = 0; i < 3; i++) {
        check(probe(), { 'closed de novo: 200': (r) => r.status === 200 });
    }
}
