<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk;

/**
 * Mesma assinatura que o VerifyPayloadSignatureMiddleware do servidor confere:
 * hex(HMAC-SHA256("{timestamp}.{MÉTODO}.{path}.{corpo bruto}", segredo)), com path sem query string.
 */
final readonly class PayloadSigner
{
    public static function sign(
        #[\SensitiveParameter]
        string $secret,
        int $timestamp,
        string $method,
        string $path,
        string $rawBody,
    ): string {
        return hash_hmac('sha256', $timestamp.'.'.strtoupper($method).'.'.$path.'.'.$rawBody, $secret);
    }
}
