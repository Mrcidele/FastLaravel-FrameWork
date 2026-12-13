<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Http\Middleware\VerifyPayloadSignatureMiddleware;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

trait InteractsWithSignedApi
{
    /**
     * Requisição de escrita completa em 1 linha: Idempotency-Key (UUID) gerada, X-Timestamp e X-Signature válidos.
     * Um Idempotency-Key passado em $headers prevalece (útil para testar repetição).
     * $signer: "api" (clientes) ou "deposits" (webhook do provedor), como no middleware.
     *
     * @param  array<mixed>  $data
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    protected function postSigned(string $uri, array $data = [], array $headers = [], string $signer = 'api'): TestResponse
    {
        return $this->signedPostJson($uri, $data, $headers + ['Idempotency-Key' => (string) Str::uuid7()], $signer);
    }

    /**
     * Só assina: não acrescenta Idempotency-Key (para testar a validação dela).
     *
     * @param  array<mixed>  $data
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    protected function signedPostJson(string $uri, array $data = [], array $headers = [], string $signer = 'api'): TestResponse
    {
        return $this->postJson($uri, $data, $headers + $this->signatureHeaders('POST', $uri, (string) json_encode($data), signer: $signer));
    }

    /**
     * @return array{X-Timestamp: string, X-Signature: string}
     */
    protected function signatureHeaders(string $method, string $uri, string $body, ?int $timestamp = null, string $signer = 'api'): array
    {
        $timestamp = (string) ($timestamp ?? CarbonImmutable::now()->getTimestamp());
        $secret = config(VerifyPayloadSignatureMiddleware::SECRETS[$signer]);
        $this->assertIsString($secret);

        return [
            'X-Timestamp' => $timestamp,
            'X-Signature' => VerifyPayloadSignatureMiddleware::sign(
                $secret, $timestamp, $method, (string) parse_url($uri, PHP_URL_PATH), $body,
            ),
        ];
    }
}
