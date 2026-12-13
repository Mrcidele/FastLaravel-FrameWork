<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

final readonly class ReconciliationReportDTO
{
    /**
     * @param  list<WalletBalanceSnapshotDTO>  $discrepancies  saldo gravado ≠ soma do ledger
     * @param  list<LedgerChainViolationDTO>  $chainViolations  cadeia HMAC quebrada
     */
    public function __construct(
        public int $auditedCount,
        public int $discrepanciesCount,
        public array $discrepancies,
        public int $chainViolationsCount,
        public array $chainViolations,
        public string $engine,
    ) {}

    public function isClean(): bool
    {
        return $this->discrepanciesCount === 0 && $this->chainViolationsCount === 0;
    }
}
