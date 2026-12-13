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
use Illuminate\Database\Eloquent\Builder;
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
        return $this->topLevel($userId, $currency)->lockForUpdate()->first();
    }

    public function findByUserId(int $userId): ?Wallet
    {
        return $this->topLevel($userId)->first();
    }

    public function consolidatedBalance(int $walletId): int
    {
        return (int) $this->model->newQuery()
            ->where(static fn ($query) => $query->whereKey($walletId)->orWhere('parent_wallet_id', $walletId))
            ->sum('balance_cents');
    }

    public function findCreditTargetForUpdate(int $userId, string $currency): ?Wallet
    {
        $wallet = $this->topLevel($userId, $currency)->first(['id']);
        if ($wallet === null) {
            return null;
        }

        return $this->findByIdForUpdate($this->pickCreditTarget($wallet->id));
    }

    public function findTransferWalletsForUpdate(int $fromUserId, int $toUserId): array
    {
        $from = $this->topLevel($fromUserId)->value('id');
        $to = $this->topLevel($toUserId)->value('id');

        $toTarget = $to === null ? null : $this->pickCreditTarget((int) $to);
        $locked = $this->lockInOrder(array_values(array_filter([$from === null ? null : (int) $from, $toTarget])));

        return [
            'from' => $from === null ? null : ($locked[(int) $from] ?? null),
            'to' => $toTarget === null ? null : ($locked[$toTarget] ?? null),
        ];
    }

    public function lockInOrder(array $walletIds): array
    {
        return $this->model->newQuery()
            ->whereKey($walletIds)
            ->orderBy('user_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id')
            ->all();
    }

    public function findByIdForUpdate(int $walletId): ?Wallet
    {
        return $this->model->newQuery()->whereKey($walletId)->lockForUpdate()->first();
    }

    public function findShards(int $parentWalletId): array
    {
        return array_values($this->model->newQuery()
            ->where('parent_wallet_id', $parentWalletId)
            ->orderBy('shard_index')
            ->get()
            ->all());
    }

    public function createShard(Wallet $parent, int $shardIndex): Wallet
    {
        return $this->model->newQuery()->create([
            'user_id' => $parent->user_id,
            'currency' => $parent->currency,
            'parent_wallet_id' => $parent->id,
            'shard_index' => $shardIndex,
        ]);
    }

    public function findByUserIdAndCurrenciesForUpdate(int $userId, array $currencies): array
    {
        return $this->model->newQuery()
            ->where('user_id', $userId)
            ->whereNull('parent_wallet_id')
            ->whereIn('currency', $currencies)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('currency')
            ->all();
    }

    public function paginateLedgerEntries(int $walletId, ?EntryType $type = null, int $perPage = 25, ?string $cursor = null): CursorPaginator
    {
        $walletIds = $this->model->newQuery()->where('parent_wallet_id', $walletId)->pluck('id')->prepend($walletId)->all();

        return $this->ledgerEntry->newQuery()
            ->select(['id', 'reference_id', 'type', 'amount_cents', 'balance_after_cents', 'description', 'created_at'])
            ->whereIn('wallet_id', $walletIds)
            ->when($type !== null, static fn ($query) => $query->where('type', $type))
            ->orderByDesc('id')
            ->cursorPaginate($perPage, ['*'], 'cursor', $cursor);
    }

    public function firstOrCreateForUser(int $userId, string $currency): Wallet
    {
        // firstOrCreate usa createOrFirst: uma corrida na constraint unique(user_id, currency, shard_index)
        // devolve a existente. shard_index 0 = carteira de topo (nunca um shard).
        return $this->model->newQuery()->firstOrCreate(['user_id' => $userId, 'currency' => $currency, 'shard_index' => 0]);
    }

    /**
     * Carteiras de topo (sem shards) do usuário, da mais antiga para a mais nova; a primeira é a principal.
     *
     * @return Builder<Wallet>
     */
    private function topLevel(int $userId, ?string $currency = null): Builder
    {
        return $this->model->newQuery()
            ->where('user_id', $userId)
            ->whereNull('parent_wallet_id')
            ->when($currency !== null, static fn ($query) => $query->where('currency', $currency))
            ->orderBy('id');
    }

    /**
     * Shard sorteado (random_int, distribuição uniforme) da carteira; sem shards, a própria carteira.
     */
    private function pickCreditTarget(int $walletId): int
    {
        $shardIds = $this->model->newQuery()->where('parent_wallet_id', $walletId)->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all();

        return $shardIds === [] ? $walletId : $shardIds[random_int(0, count($shardIds) - 1)];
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
