<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\LedgerChainViolationDTO;
use App\DTOs\Finance\ReconciliationReportDTO;
use App\DTOs\Finance\WalletBalanceSnapshotDTO;
use App\Enums\Finance\ChainVerificationStatus;
use App\Events\Finance\LedgerChainViolationDetected;
use App\Events\Finance\WalletDiscrepancyDetected;
use App\Repositories\Contracts\WalletRepositoryInterface;
use App\Services\Rust\RustLedgerBridge;
use Illuminate\Contracts\Events\Dispatcher;
use Psr\Log\LoggerInterface;

final readonly class ReconcileWalletsService
{
    public const int DEFAULT_CHUNK_SIZE = 500;

    public function __construct(
        private WalletRepositoryInterface $walletRepository,
        private LoggerInterface $logger,
        private Dispatcher $events,
        private RustLedgerBridge $ledgerBridge,
    ) {}

    public function execute(int $chunkSize = self::DEFAULT_CHUNK_SIZE): ReconciliationReportDTO
    {
        $auditedCount = 0;
        /** @var list<WalletBalanceSnapshotDTO> $discrepancies */
        $discrepancies = [];
        /** @var list<LedgerChainViolationDTO> $chainViolations */
        $chainViolations = [];

        $this->walletRepository->chunkByIdForReconciliation(
            $chunkSize,
            function (array $snapshots) use (&$auditedCount, &$discrepancies, &$chainViolations, $chunkSize): void {
                foreach ($snapshots as $snapshot) {
                    $auditedCount++;

                    if ($snapshot->ledgerBalanceCents !== $snapshot->storedBalanceCents) {
                        $discrepancies[] = $snapshot;
                        $this->reportDiscrepancy($snapshot);
                    }

                    $violation = $this->verifyChain($snapshot, $chunkSize);
                    if ($violation !== null) {
                        $chainViolations[] = $violation;
                        $this->reportChainViolation($violation);
                    }
                }
            },
        );

        return new ReconciliationReportDTO(
            $auditedCount,
            count($discrepancies),
            $discrepancies,
            count($chainViolations),
            $chainViolations,
            $this->ledgerBridge->engine(),
        );
    }

    /**
     * Revalida a cadeia HMAC da carteira até o último lançamento visto no snapshot (lançamentos
     * posteriores, gravados durante a auditoria, ficam para a próxima execução) e confere a âncora.
     */
    private function verifyChain(WalletBalanceSnapshotDTO $snapshot, int $chunkSize): ?LedgerChainViolationDTO
    {
        $violation = fn (ChainVerificationStatus $status, ?int $entryId): LedgerChainViolationDTO => new LedgerChainViolationDTO(
            $snapshot->walletId, $snapshot->userId, $status, $entryId,
        );

        if ($snapshot->lastEntryId === null) {
            return $snapshot->lastEntryHash === null ? null : $violation(ChainVerificationStatus::ANCHOR_MISMATCH, null);
        }

        $balance = 0;
        $previousHash = null;
        $keyVersion = null;
        $failure = null;

        $this->walletRepository->chunkLedgerChain(
            $snapshot->walletId,
            $snapshot->lastEntryId,
            $chunkSize,
            function (array $entries) use ($snapshot, $violation, &$balance, &$previousHash, &$keyVersion, &$failure): bool {
                $result = $this->ledgerBridge->verifyChain($snapshot->walletId, $entries, $balance, $previousHash, $keyVersion);

                if (! $result->isValid()) {
                    $failure = $violation($result->status, $entries[$result->failedIndex ?? 0]->id ?? null);

                    return false;
                }

                $balance = $result->finalBalanceCents;
                $previousHash = $result->lastHash;
                $keyVersion = $result->lastKeyVersion;

                return true;
            },
        );

        if ($failure !== null) {
            return $failure;
        }

        $anchored = $snapshot->lastEntryHash !== null
            && $previousHash !== null
            && hash_equals($snapshot->lastEntryHash, $previousHash);

        return $anchored ? null : $violation(ChainVerificationStatus::ANCHOR_MISMATCH, $snapshot->lastEntryId);
    }

    private function reportDiscrepancy(WalletBalanceSnapshotDTO $snapshot): void
    {
        $this->events->dispatch(new WalletDiscrepancyDetected($snapshot));
        $this->logger->critical('wallet_discrepancy_detected', [
            'wallet_id' => $snapshot->walletId,
            'user_id' => $snapshot->userId,
            'stored_balance_cents' => $snapshot->storedBalanceCents,
            'ledger_balance_cents' => $snapshot->ledgerBalanceCents,
            'difference_cents' => $snapshot->differenceCents(),
        ]);
    }

    private function reportChainViolation(LedgerChainViolationDTO $violation): void
    {
        $this->events->dispatch(new LedgerChainViolationDetected($violation));
        $this->logger->critical('ledger_chain_violation_detected', [
            'wallet_id' => $violation->walletId,
            'user_id' => $violation->userId,
            'status' => $violation->status->value,
            'entry_id' => $violation->entryId,
            'engine' => $this->ledgerBridge->engine(),
        ]);
    }
}
