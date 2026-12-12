<?php

declare(strict_types=1);

namespace App\Exceptions\Finance;

use DomainException;

/**
 * A mesma Idempotency-Key foi reutilizada com outro payload ou por outro usuário.
 */
final class IdempotencyKeyConflictException extends DomainException {}
