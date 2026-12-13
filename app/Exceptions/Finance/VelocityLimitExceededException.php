<?php

declare(strict_types=1);

namespace App\Exceptions\Finance;

use DomainException;
use Throwable;

final class VelocityLimitExceededException extends DomainException
{
    public function __construct(
        string $message,
        public readonly int $retryAfterSeconds,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
