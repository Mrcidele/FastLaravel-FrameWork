<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Http\Middleware\VerifyPayloadSignatureMiddleware;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

trait SignsApiRequests
{
    /**
     * postJson com X-Timestamp/X-Signature válidos para o corpo que o postJson vai enviar.
     *
     * @param  array<mixed>  $data
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    protected function signedPostJson(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->postJson($uri, $data, $headers + $this->signatureHeaders('POST', $uri, (string) json_encode($data)));
    }

    /**
     * @return array{X-Timestamp: string, X-Signature: string}
     */
    protected function signatureHeaders(string $method, string $uri, string $body, ?int $timestamp = null): array
    {
        $timestamp = (string) ($timestamp ?? CarbonImmutable::now()->getTimestamp());
        $secret = config('finance.api_signing_secret');
        $this->assertIsString($secret);

        return [
            'X-Timestamp' => $timestamp,
            'X-Signature' => VerifyPayloadSignatureMiddleware::sign(
                $secret, $timestamp, $method, (string) parse_url($uri, PHP_URL_PATH), $body,
            ),
        ];
    }
}
