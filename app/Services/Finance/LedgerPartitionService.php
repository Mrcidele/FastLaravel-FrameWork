<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\LedgerPartitionResultDTO;
use App\Enums\Finance\PartitionStatus;
use App\Repositories\Contracts\LedgerPartitionRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

final readonly class LedgerPartitionService
{
    public function __construct(
        private LedgerPartitionRepositoryInterface $partitionRepository,
        private LoggerInterface $logger,
    ) {}

    public function isSupported(): bool
    {
        return $this->partitionRepository->isPartitioned();
    }

    /**
     * Garante as partições mensais do mês de $now e dos $monthsAhead seguintes (idempotente).
     *
     * @return list<LedgerPartitionResultDTO>
     */
    public function ensure(CarbonImmutable $now, int $monthsAhead = 2): array
    {
        $results = [];
        $start = $now->startOfMonth();

        for ($i = 0; $i <= $monthsAhead; $i++) {
            $month = $start->addMonths($i);
            $status = DB::transaction(fn (): PartitionStatus => $this->ensureMonth($month));
            $name = $this->partitionRepository->monthlyPartitionName($month);

            if ($status === PartitionStatus::BLOCKED) {
                $this->logger->critical('Partição mensal do ledger não pôde ser criada: a partição default já tem lançamentos do mês.', [
                    'partition' => $name,
                    'month' => $month->format('Y-m'),
                ]);
            }

            $results[] = new LedgerPartitionResultDTO($name, $month->format('Y-m'), $status);
        }

        return $results;
    }

    private function ensureMonth(CarbonImmutable $month): PartitionStatus
    {
        if ($this->partitionRepository->monthlyPartitionExists($month)) {
            return PartitionStatus::EXISTING;
        }

        if ($this->partitionRepository->defaultPartitionHasRowsIn($month)) {
            return PartitionStatus::BLOCKED;
        }

        $this->partitionRepository->createMonthlyPartition($month);

        return PartitionStatus::CREATED;
    }
}
