<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Exceptions;

use Throwable;

/**
 * Circuit breaker do edge_gateway aberto ou serviço indisponível (503). `retryAfter` vem do header Retry-After (segundos).
 */
final class ServiceUnavailableException extends LedgerEdgeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        string $message,
        int $status,
        public readonly ?int $retryAfter = null,
        array $errors = [],
        ?string $traceId = null,
        ?string $requestId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $errors, $traceId, $requestId, $previous);
    }
}
