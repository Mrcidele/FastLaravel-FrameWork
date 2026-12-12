<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

final readonly class ReconciliationReportDTO
{
    /**
     * @param  list<WalletBalanceSnapshotDTO>  $discrepancies
     */
    public function __construct(
        public int $auditedCount,
        public int $discrepanciesCount,
        public array $discrepancies,
    ) {}
}
