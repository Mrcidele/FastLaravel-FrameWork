<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Exceptions;

/**
 * Dados inválidos ou regra de negócio violada: saldo insuficiente, chave de destino inválida (422).
 */
final class ValidationException extends LedgerEdgeException {}
