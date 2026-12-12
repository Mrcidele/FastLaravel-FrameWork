<?php

declare(strict_types=1);

namespace App\Enums\Finance;

enum PaymentStatus: string
{
    case PENDING = 'pending';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case REFUNDED = 'refunded';

    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::PENDING => in_array($target, [self::COMPLETED, self::FAILED], true),
            self::COMPLETED => $target === self::REFUNDED,
            self::FAILED, self::REFUNDED => false,
        };
    }
}
