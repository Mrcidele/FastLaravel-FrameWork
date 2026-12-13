<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

final readonly class ScheduledRunSummaryDTO
{
    public function __construct(
        public int $executed,
        public int $failed,
        public int $skipped,
    ) {}
}
