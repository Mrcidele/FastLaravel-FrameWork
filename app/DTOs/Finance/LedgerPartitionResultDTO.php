<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Enums\Finance\PartitionStatus;

final readonly class LedgerPartitionResultDTO
{
    public function __construct(
        public string $name,
        public string $month,
        public PartitionStatus $status,
    ) {}
}
