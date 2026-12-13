<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\ListLedgerEntriesDTO;
use App\DTOs\Finance\WalletSummaryDTO;
use App\Models\LedgerEntry;
use App\Models\Wallet;
use App\Repositories\Contracts\WalletRepositoryInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final readonly class WalletQueryService
{
    public const int ENTRIES_PER_PAGE = 25;

    public function __construct(
        private WalletRepositoryInterface $walletRepository,
    ) {}

    /**
     * Saldo consolidado da carteira principal: ela + seus shards.
     */
    public function summaryForUser(int $userId): WalletSummaryDTO
    {
        $wallet = $this->findForUser($userId);

        return new WalletSummaryDTO($wallet->id, $this->walletRepository->consolidatedBalance($wallet->id), $wallet->currency);
    }

    private function findForUser(int $userId): Wallet
    {
        return $this->walletRepository->findByUserId($userId)
            ?? throw (new ModelNotFoundException)->setModel(Wallet::class);
    }

    /**
     * @return CursorPaginator<int, LedgerEntry>
     */
    public function listEntries(ListLedgerEntriesDTO $dto): CursorPaginator
    {
        $wallet = $this->findForUser($dto->userId);

        return $this->walletRepository->paginateLedgerEntries($wallet->id, $dto->type, self::ENTRIES_PER_PAGE, $dto->cursor);
    }
}
