<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Exceptions;

/**
 * Falha de rede ou timeout antes de haver resposta HTTP (status 0).
 */
final class TransportException extends LedgerEdgeException {}
