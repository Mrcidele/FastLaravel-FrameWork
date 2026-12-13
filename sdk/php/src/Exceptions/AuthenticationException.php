<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Exceptions;

/**
 * Token Sanctum ausente/inválido ou assinatura ausente, expirada ou inválida (401).
 */
final class AuthenticationException extends LedgerEdgeException {}
