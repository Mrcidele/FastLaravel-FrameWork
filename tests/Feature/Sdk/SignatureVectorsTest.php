<?php

declare(strict_types=1);

namespace Tests\Feature\Sdk;

use App\Http\Middleware\VerifyPayloadSignatureMiddleware;
use Carbon\CarbonImmutable;
use FastLaravel\LedgerSdk\Exceptions\LedgerEdgeException;
use FastLaravel\LedgerSdk\LedgerEdgeClient;
use FastLaravel\LedgerSdk\Models\TransferInput;
use FastLaravel\LedgerSdk\Models\WithdrawalInput;
use FastLaravel\LedgerSdk\PayloadSigner;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * sdk/test-vectors/signature.json foi calculado fora de PHP e TS (Python hmac). O SDK TypeScript confere os
 * mesmos vetores em sdk/typescript/test: se os dois SDKs batem com eles e o middleware os aceita, as três
 * implementações são byte a byte iguais.
 */
final class SignatureVectorsTest extends TestCase
{
    /**
     * @return array{secret: string, vectors: list<array{name: string, timestamp: int, method: string, path: string, body: string, signature: string}>}
     */
    private static function vectors(): array
    {
        /** @var array{secret: string, vectors: list<array{name: string, timestamp: int, method: string, path: string, body: string, signature: string}>} */
        return json_decode((string) file_get_contents(__DIR__.'/../../../sdk/test-vectors/signature.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return iterable<string, array{array{name: string, timestamp: int, method: string, path: string, body: string, signature: string}}>
     */
    public static function provideVectors(): iterable
    {
        foreach (self::vectors()['vectors'] as $vector) {
            yield $vector['name'] => [$vector];
        }
    }

    /**
     * @param  array{name: string, timestamp: int, method: string, path: string, body: string, signature: string}  $vector
     */
    #[DataProvider('provideVectors')]
    public function test_sdk_signer_and_middleware_agree_with_vector(array $vector): void
    {
        $secret = self::vectors()['secret'];
        $this->assertSame($vector['signature'], PayloadSigner::sign($secret, $vector['timestamp'], $vector['method'], $vector['path'], $vector['body']));
        $this->assertSame($vector['signature'], VerifyPayloadSignatureMiddleware::sign(
            $secret, (string) $vector['timestamp'], strtoupper($vector['method']), $vector['path'], $vector['body'],
        ));

        config()->set('finance.api_signing_secret', $secret);
        CarbonImmutable::setTestNow(CarbonImmutable::createFromTimestamp($vector['timestamp']));

        $this->assertSame(200, $this->throughMiddleware($vector, $vector['body'])->getStatusCode(), 'middleware aceita o vetor');
        $this->assertSame(401, $this->throughMiddleware($vector, $vector['body'].' ')->getStatusCode(), 'um byte a mais invalida');
    }

    public function test_client_generates_the_vector_bytes_and_signature(): void
    {
        ['secret' => $secret, 'vectors' => $vectors] = self::vectors();
        $calls = [
            0 => fn (LedgerEdgeClient $c) => $c->transfer(TransferInput::toUser(2, 1500, 'Aluguel')),
            1 => fn (LedgerEdgeClient $c) => $c->transfer(TransferInput::toKey('bia@example.com', 1, 'Divisão do café ☕')),
            2 => fn (LedgerEdgeClient $c) => $c->refundTransfer('0193b6f2-7c1a-7d3e-9f00-1a2b3c4d5e6f'),
            3 => fn (LedgerEdgeClient $c) => $c->requestWithdrawal(new WithdrawalInput(2500, 'pix:+55 11/98888-7777')),
        ];

        foreach ($calls as $index => $call) {
            $vector = $vectors[$index];
            /** @var list<ClientRequest> $sent */
            $sent = [];
            $factory = new Factory;
            $factory->fake(function (ClientRequest $request) use (&$sent) {
                $sent[] = $request;

                return Factory::response(['message' => 'capturado'], 418);
            });
            $client = new LedgerEdgeClient($factory, 'http://127.0.0.1:8080/', 'token', $secret, clock: fn (): int => $vector['timestamp']);

            try {
                $call($client);
            } catch (LedgerEdgeException) {
                // 418 do fake: só interessa a requisição enviada.
            }

            $this->assertCount(1, $sent, $vector['name']);
            $this->assertSame($vector['body'], $sent[0]->body(), $vector['name'].': corpo enviado = corpo assinado');
            $this->assertSame('http://127.0.0.1:8080'.$vector['path'], $sent[0]->url());
            $this->assertSame((string) $vector['timestamp'], $sent[0]->header('X-Timestamp')[0]);
            $this->assertSame($vector['signature'], $sent[0]->header('X-Signature')[0], $vector['name']);
        }
    }

    /**
     * @param  array{timestamp: int, method: string, path: string, signature: string}  $vector
     */
    private function throughMiddleware(array $vector, string $body): Response
    {
        $request = Request::create($vector['path'], strtoupper($vector['method']), server: [
            'HTTP_X_TIMESTAMP' => (string) $vector['timestamp'],
            'HTTP_X_SIGNATURE' => $vector['signature'],
            'CONTENT_TYPE' => 'application/json',
        ], content: $body);

        return $this->app->make(VerifyPayloadSignatureMiddleware::class)
            ->handle($request, fn (): Response => new Response('ok'));
    }
}
