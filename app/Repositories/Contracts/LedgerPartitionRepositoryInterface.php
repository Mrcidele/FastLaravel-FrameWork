<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use Carbon\CarbonImmutable;

interface LedgerPartitionRepositoryInterface
{
    /**
     * true só no PostgreSQL com ledger_entries particionada (nos demais drivers não há o que fazer).
     */
    public function isPartitioned(): bool;

    public function monthlyPartitionName(CarbonImmutable $month): string;

    public function monthlyPartitionExists(CarbonImmutable $month): bool;

    public function defaultPartitionHasRowsIn(CarbonImmutable $month): bool;

    /**
     * Cria a partição [mês, mês + 1) com trigger anti-TRUNCATE (deve rodar dentro de transação).
     */
    public function createMonthlyPartition(CarbonImmutable $month): void;
}
