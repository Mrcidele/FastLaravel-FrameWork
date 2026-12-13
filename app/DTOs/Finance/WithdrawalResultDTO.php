<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Models\LedgerEntry;

final readonly class WithdrawalResultDTO
{
    public function __construct(
        public string $referenceId,
        public string $currency,
        public LedgerEntry $debit,
        public bool $replayed,
    ) {}
}
