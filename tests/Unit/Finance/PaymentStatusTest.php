<?php

declare(strict_types=1);

namespace Tests\Unit\Finance;

use App\Enums\Finance\PaymentStatus;
use PHPUnit\Framework\TestCase;

final class PaymentStatusTest extends TestCase
{
    public function test_allowed_transitions(): void
    {
        $allowed = [
            'pending' => ['completed', 'failed'],
            'completed' => ['refunded'],
            'failed' => [],
            'refunded' => [],
        ];

        foreach (PaymentStatus::cases() as $from) {
            foreach (PaymentStatus::cases() as $to) {
                $this->assertSame(
                    in_array($to->value, $allowed[$from->value], true),
                    $from->canTransitionTo($to),
                    "{$from->value} -> {$to->value}",
                );
            }
        }
    }
}
