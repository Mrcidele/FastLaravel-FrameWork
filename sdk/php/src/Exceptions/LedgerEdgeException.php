<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Erro devolvido pela API (ou pela borda). Subclasses para os status tratados pelo cliente:
 * 401, 409, 422, 429 e 503; os demais (403, 404, 5xx) chegam como esta classe.
 */
class LedgerEdgeException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors  erros de validação por campo (422)
     */
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly array $errors = [],
        public readonly ?string $traceId = null,
        public readonly ?string $requestId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }
}
