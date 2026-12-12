<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Models\LedgerEntry;
use App\Models\Transfer;

final readonly class RefundResultDTO
{
    public function __construct(
        public Transfer $transfer,
        public string $refundReferenceId,
        public LedgerEntry $debit,
        public LedgerEntry $credit,
        public bool $replayed,
    ) {}
}
