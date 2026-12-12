<?php

declare(strict_types=1);

namespace App\Events\Finance;

use App\DTOs\Finance\WalletBalanceSnapshotDTO;
use Illuminate\Foundation\Events\Dispatchable;

final class WalletDiscrepancyDetected
{
    use Dispatchable;

    public function __construct(
        public readonly WalletBalanceSnapshotDTO $snapshot,
    ) {}
}
