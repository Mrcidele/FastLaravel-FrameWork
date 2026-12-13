<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Finance\LedgerChainEntryDTO;
use App\DTOs\Finance\WalletBalanceSnapshotDTO;
use App\Enums\Finance\EntryType;
use App\Models\LedgerEntry;
use App\Models\Wallet;
use App\Repositories\Contracts\WalletRepositoryInterface;
use App\Services\Rust\RustLedgerBridge;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Support\Collection;

final readonly class EloquentWalletRepository implements WalletRepositoryInterface
{
    public function __construct(
        private Wallet $model,
        private LedgerEntry $ledgerEntry,
        private RustLedgerBridge $ledgerBridge,
    ) {}

    public function findByUserIdForUpdate(int $userId, ?string $currency = null): ?Wallet
    {
        return $this->model->newQuery()
            ->where('user_id', $userId)
            ->when($currency !== null, static fn ($query) => $query->where('currency', $currency))
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
    }

    public function findByUserId(int $userId): ?Wallet
    {
        return $this->model->newQuery()->where('user_id', $userId)->orderBy('id')->first();
    }

    public function findByUserIdAndCurrenciesForUpdate(int $userId, array $currencies): array
    {
        return $this->model->newQuery()
            ->where('user_id', $userId)
            ->whereIn('currency', $currencies)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('currency')
            ->all();
    }

    public function paginateLedgerEntries(int $walletId, ?EntryType $type = null, int $perPage = 25, ?string $cursor = null): CursorPaginator
    {
        return $this->ledgerEntry->newQuery()
            ->select(['id', 'reference_id', 'type', 'amount_cents', 'balance_after_cents', 'description', 'created_at'])
            ->where('wallet_id', $walletId)
            ->when($type !== null, static fn ($query) => $query->where('type', $type))
            ->orderByDesc('id')
            ->cursorPaginate($perPage, ['*'], 'cursor', $cursor);
    }

    public function findUserIdByWalletId(int $walletId): int
    {
        return (int) $this->model->newQuery()->whereKey($walletId)->valueOrFail('user_id');
    }

    public function firstOrCreateForUser(int $userId, string $currency): Wallet
    {
        // firstOrCreate usa createOrFirst: uma corrida na constraint unique(user_id, currency) devolve a existente.
        return $this->model->newQuery()->firstOrCreate(['user_id' => $userId, 'currency' => $currency]);
    }

    public function findTwoForUpdateOrdered(int $firstUserId, int $secondUserId): array
    {
        $ids = [$firstUserId, $secondUserId];
        sort($ids);

        // Carteira principal = a de menor id de cada usuário.
        $primaryIds = $this->model->newQuery()->toBase()
            ->selectRaw('MIN(id)')
            ->whereIn('user_id', $ids)
            ->groupBy('user_id');

        return $this->model->newQuery()
            ->whereIn('id', $primaryIds)
            ->orderBy('user_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('user_id')
            ->all();
    }

    public function appendLedgerEntry(
        Wallet $wallet,
        EntryType $type,
        int $amountCents,
        string $referenceId,
        string $idempotencyKey,
        string $description,
    ): LedgerEntry {
        $balanceAfter = $type === EntryType::CREDIT
            ? $wallet->balance_cents + $amountCents
            : $wallet->balance_cents - $amountCents;

        $keyVersion = $this->ledgerBridge->currentKeyVersion();
        $entryHash = $this->ledgerBridge->computeEntryHash(
            $keyVersion, $wallet->id, $type, $amountCents, $balanceAfter, $referenceId, $wallet->last_entry_hash,
        );

        $wallet->balance_cents = $balanceAfter;
        $wallet->last_entry_hash = $entryHash;
        $wallet->save();

        return $this->ledgerEntry->newQuery()->create([
            'wallet_id' => $wallet->id,
            'reference_id' => $referenceId,
            'idempotency_key' => $idempotencyKey,
            'type' => $type,
            'amount_cents' => $amountCents,
            'balance_after_cents' => $balanceAfter,
            'description' => $description,
            'entry_hash' => $entryHash,
            'key_version' => $keyVersion,
        ]);
    }

    public function findLedgerEntryByIdempotencyKey(string $idempotencyKey): ?LedgerEntry
    {
        return $this->ledgerEntry->newQuery()
            ->with('wallet')
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    public function chunkByIdForReconciliation(int $chunkSize, callable $callback): void
    {
        $ledgerBalance = $this->ledgerEntry->newQuery()->toBase()
            ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN amount_cents ELSE -amount_cents END), 0)', [EntryType::CREDIT->value])
            ->whereColumn('ledger_entries.wallet_id', 'wallets.id');

        // Subselect correlacionado: saldo gravado e soma do ledger saem da mesma instrução,
        // evitando falso positivo com transferência concluída entre duas leituras.
        $lastEntryId = $this->ledgerEntry->newQuery()->toBase()
            ->selectRaw('MAX(id)')
            ->whereColumn('ledger_entries.wallet_id', 'wallets.id');

        $this->model->newQuery()->toBase()
            ->select(['wallets.id', 'wallets.user_id', 'wallets.balance_cents', 'wallets.last_entry_hash'])
            ->selectSub($ledgerBalance, 'ledger_balance_cents')
            ->selectSub($lastEntryId, 'last_entry_id')
            ->chunkById($chunkSize, function (Collection $rows) use ($callback): void {
                $snapshots = [];
                foreach ($rows as $row) {
                    $snapshots[] = new WalletBalanceSnapshotDTO(
                        walletId: (int) $row->id,
                        userId: (int) $row->user_id,
                        storedBalanceCents: (int) $row->balance_cents,
                        ledgerBalanceCents: (int) $row->ledger_balance_cents,
                        lastEntryId: $row->last_entry_id === null ? null : (int) $row->last_entry_id,
                        lastEntryHash: $row->last_entry_hash === null ? null : (string) $row->last_entry_hash,
                    );
                }

                $callback($snapshots);
            }, 'wallets.id', 'id');
    }

    public function chunkLedgerChain(int $walletId, int $upToEntryId, int $chunkSize, callable $callback): void
    {
        $this->ledgerEntry->newQuery()->toBase()
            ->select(['id', 'type', 'amount_cents', 'balance_after_cents', 'reference_id', 'key_version', 'entry_hash'])
            ->where('wallet_id', $walletId)
            ->where('id', '<=', $upToEntryId)
            ->chunkById($chunkSize, function (Collection $rows) use ($callback): bool {
                $entries = [];
                foreach ($rows as $row) {
                    $entries[] = new LedgerChainEntryDTO(
                        id: (int) $row->id,
                        type: EntryType::from((string) $row->type),
                        amountCents: (int) $row->amount_cents,
                        balanceAfterCents: (int) $row->balance_after_cents,
                        referenceId: (string) $row->reference_id,
                        keyVersion: (int) $row->key_version,
                        entryHash: $row->entry_hash === null ? null : (string) $row->entry_hash,
                    );
                }

                return $callback($entries);
            });
    }
}
