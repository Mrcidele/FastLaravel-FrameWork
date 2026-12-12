<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\ReconciliationReportDTO;
use App\DTOs\Finance\WalletBalanceSnapshotDTO;
use App\Events\Finance\WalletDiscrepancyDetected;
use App\Repositories\Contracts\WalletRepositoryInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Psr\Log\LoggerInterface;

final readonly class ReconcileWalletsService
{
    public const int DEFAULT_CHUNK_SIZE = 500;

    public function __construct(
        private WalletRepositoryInterface $walletRepository,
        private LoggerInterface $logger,
        private Dispatcher $events,
    ) {}

    public function execute(int $chunkSize = self::DEFAULT_CHUNK_SIZE): ReconciliationReportDTO
    {
        $auditedCount = 0;
        /** @var list<WalletBalanceSnapshotDTO> $discrepancies */
        $discrepancies = [];

        $this->walletRepository->chunkByIdForReconciliation(
            $chunkSize,
            function (array $snapshots) use (&$auditedCount, &$discrepancies): void {
                foreach ($snapshots as $snapshot) {
                    $auditedCount++;

                    if ($snapshot->ledgerBalanceCents === $snapshot->storedBalanceCents) {
                        continue;
                    }

                    $discrepancies[] = $snapshot;
                    $this->events->dispatch(new WalletDiscrepancyDetected($snapshot));
                    $this->logger->critical('wallet_discrepancy_detected', [
                        'wallet_id' => $snapshot->walletId,
                        'user_id' => $snapshot->userId,
                        'stored_balance_cents' => $snapshot->storedBalanceCents,
                        'ledger_balance_cents' => $snapshot->ledgerBalanceCents,
                        'difference_cents' => $snapshot->differenceCents(),
                    ]);
                }
            },
        );

        return new ReconciliationReportDTO($auditedCount, count($discrepancies), $discrepancies);
    }
}
