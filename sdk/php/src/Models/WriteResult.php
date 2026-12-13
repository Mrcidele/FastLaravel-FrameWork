<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

/**
 * Resultado de uma escrita idempotente. `replayed` = o servidor devolveu o resultado original (HTTP 200)
 * porque a mesma Idempotency-Key já tinha sido usada com o mesmo payload.
 *
 * @template T of object
 */
final readonly class WriteResult
{
    /**
     * @param  T  $data
     */
    public function __construct(
        public object $data,
        public bool $replayed,
        public string $idempotencyKey,
        public ?string $traceId,
    ) {}
}
