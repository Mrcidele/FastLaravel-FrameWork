<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\Finance\EntryType;
use App\Models\LedgerEntry;
use App\Models\Wallet;
use App\Repositories\Contracts\WalletRepositoryInterface;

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
}
