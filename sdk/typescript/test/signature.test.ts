import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { LedgerEdgeClient, signPayload } from '../src/client.ts';

interface Vector {
    name: string;
    timestamp: number;
    method: string;
    path: string;
    body: string;
    signature: string;
}

// Mesmos vetores conferidos pelo SDK PHP e pelo VerifyPayloadSignatureMiddleware (tests/Feature/Sdk).
const file = JSON.parse(readFileSync(join(import.meta.dirname, '../../test-vectors/signature.json'), 'utf8')) as {
    secret: string;
    vectors: Vector[];
};

for (const vector of file.vectors) {
    test(`vetor: ${vector.name}`, async () => {
        const signature = await signPayload(file.secret, vector.timestamp, vector.method, vector.path, vector.body);
        assert.equal(signature, vector.signature);

        // Implementação independente (node:crypto) sobre os mesmos bytes UTF-8.
        const independent = createHmac('sha256', file.secret)
            .update(`${vector.timestamp}.${vector.method.toUpperCase()}.${vector.path}.${vector.body}`, 'utf8')
            .digest('hex');
        assert.equal(independent, vector.signature);
    });
}

test('o cliente gera os mesmos bytes e a mesma assinatura dos vetores', async () => {
    const calls: Array<(client: LedgerEdgeClient) => Promise<unknown>> = [
        (c) => c.transfer({ to_user_id: 2, amount_cents: 1500, description: 'Aluguel' }),
        (c) => c.transfer({ to_key: 'bia@example.com', amount_cents: 1, description: 'Divisão do café ☕' }),
        (c) => c.refundTransfer('0193b6f2-7c1a-7d3e-9f00-1a2b3c4d5e6f'),
        (c) => c.requestWithdrawal({ amount_cents: 2500, destination: 'pix:+55 11/98888-7777' }),
    ];

    for (const [index, call] of calls.entries()) {
        const vector = file.vectors[index];
        assert.ok(vector);
        const sent: Array<{ url: string; init: RequestInit }> = [];
        const client = new LedgerEdgeClient({
            baseUrl: 'http://127.0.0.1:8080/',
            token: 'token',
            signingSecret: file.secret,
            now: () => vector.timestamp * 1000 + 999,
            fetch: async (url, init) => {
                sent.push({ url: String(url), init: init ?? {} });
                return new Response('{"message":"capturado"}', { status: 418 });
            },
        });

        await assert.rejects(call(client));
        assert.equal(sent.length, 1);
        const [request] = sent;
        assert.ok(request);
        const headers = request.init.headers as Record<string, string>;
        assert.equal(request.url, `http://127.0.0.1:8080${vector.path}`);
        assert.equal(request.init.body, vector.body, `${vector.name}: corpo enviado = corpo assinado`);
        assert.equal(headers['X-Timestamp'], String(vector.timestamp));
        assert.equal(headers['X-Signature'], vector.signature, vector.name);
    }
});
