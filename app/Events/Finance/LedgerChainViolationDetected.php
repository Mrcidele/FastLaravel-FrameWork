<?php

declare(strict_types=1);

namespace App\Events\Finance;

use App\DTOs\Finance\LedgerChainViolationDTO;
use Illuminate\Foundation\Events\Dispatchable;

final class LedgerChainViolationDetected
{
    use Dispatchable;

    public function __construct(
        public readonly LedgerChainViolationDTO $violation,
    ) {}
}
