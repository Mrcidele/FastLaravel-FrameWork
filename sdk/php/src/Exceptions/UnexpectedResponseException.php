<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Exceptions;

/**
 * Resposta sem o formato do contrato docs/openapi.yaml.
 */
final class UnexpectedResponseException extends LedgerEdgeException {}
