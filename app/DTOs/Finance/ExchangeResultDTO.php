<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Enums\Finance\Currency;
use App\Models\LedgerEntry;

final readonly class ExchangeResultDTO
{
    public function __construct(
        public string $referenceId,
        public Currency $fromCurrency,
        public Currency $toCurrency,
        public int $rateMicros,
        public LedgerEntry $debit,
        public LedgerEntry $credit,
        public bool $replayed,
    ) {}
}
