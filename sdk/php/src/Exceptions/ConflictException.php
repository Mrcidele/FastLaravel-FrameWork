<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Exceptions;

/**
 * Idempotency-Key (ou external_transaction_id) reutilizada com outros dados, requisição idêntica em voo ou transição de status inválida (409).
 */
final class ConflictException extends LedgerEdgeException {}
