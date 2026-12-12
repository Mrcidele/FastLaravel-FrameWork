<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Finance\WalletBalanceSnapshotDTO;
use App\Enums\Finance\EntryType;
use App\Models\LedgerEntry;
use App\Models\Wallet;
use App\Repositories\Contracts\WalletRepositoryInterface;
use Illuminate\Support\Collection;

final readonly class EloquentWalletRepository implements WalletRepositoryInterface
{
    public function __construct(
        private Wallet $model,
        private LedgerEntry $ledgerEntry,
    ) {}

    public function findByUserIdForUpdate(int $userId): ?Wallet
    {
        return $this->model->newQuery()->where('user_id', $userId)->lockForUpdate()->first();
    }

    public function findUserIdByWalletId(int $walletId): int
    {
        return (int) $this->model->newQuery()->whereKey($walletId)->valueOrFail('user_id');
    }

    public function firstOrCreateForUser(int $userId, string $currency): Wallet
    {
        // firstOrCreate usa createOrFirst: uma corrida na constraint unique(user_id) devolve a existente.
        return $this->model->newQuery()->firstOrCreate(
            ['user_id' => $userId],
            ['currency' => $currency],
        );
    }

    public function findTwoForUpdateOrdered(int $firstUserId, int $secondUserId): array
    {
        $ids = [$firstUserId, $secondUserId];
        sort($ids);

        return $this->model->newQuery()
            ->whereIn('user_id', $ids)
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

        $wallet->balance_cents = $balanceAfter;
        $wallet->save();

        return $this->ledgerEntry->newQuery()->create([
            'wallet_id' => $wallet->id,
            'reference_id' => $referenceId,
            'idempotency_key' => $idempotencyKey,
            'type' => $type,
            'amount_cents' => $amountCents,
            'balance_after_cents' => $balanceAfter,
            'description' => $description,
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
        $this->model->newQuery()->toBase()
            ->select(['wallets.id', 'wallets.user_id', 'wallets.balance_cents'])
            ->selectSub($ledgerBalance, 'ledger_balance_cents')
            ->chunkById($chunkSize, function (Collection $rows) use ($callback): void {
                $snapshots = [];
                foreach ($rows as $row) {
                    $snapshots[] = new WalletBalanceSnapshotDTO(
                        walletId: (int) $row->id,
                        userId: (int) $row->user_id,
                        storedBalanceCents: (int) $row->balance_cents,
                        ledgerBalanceCents: (int) $row->ledger_balance_cents,
                    );
                }

                $callback($snapshots);
            }, 'wallets.id', 'id');
    }
}
