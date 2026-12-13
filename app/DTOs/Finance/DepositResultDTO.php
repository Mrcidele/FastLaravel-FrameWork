<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Models\LedgerEntry;

final readonly class DepositResultDTO
{
    public function __construct(
        public string $referenceId,
        public string $externalTransactionId,
        public string $currency,
        public LedgerEntry $credit,
        public bool $replayed,
    ) {}
}
