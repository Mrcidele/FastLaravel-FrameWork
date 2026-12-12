<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Finance\WalletBalanceSnapshotDTO;
use App\Enums\Finance\EntryType;
use App\Models\LedgerEntry;
use App\Models\Wallet;

interface WalletRepositoryInterface
{
    public function findByUserIdForUpdate(int $userId): ?Wallet;

    /**
     * Leitura sem trava, usada só para descobrir a ordem de travamento por user_id.
     */
    public function findUserIdByWalletId(int $walletId): int;

    /**
     * Idempotente: devolve a carteira existente ou cria uma com saldo zero.
     */
    public function firstOrCreateForUser(int $userId, string $currency): Wallet;

    /**
     * Trava as duas carteiras sempre em ordem crescente de user_id (previne deadlock cruzado).
     *
     * @return array<int, Wallet> indexado por user_id
     */
    public function findTwoForUpdateOrdered(int $firstUserId, int $secondUserId): array;

    /**
     * Cria o lançamento imutável e atualiza o saldo da carteira (deve rodar dentro de transação).
     */
    public function appendLedgerEntry(
        Wallet $wallet,
        EntryType $type,
        int $amountCents,
        string $referenceId,
        string $idempotencyKey,
        string $description,
    ): LedgerEntry;

    public function findLedgerEntryByIdempotencyKey(string $idempotencyKey): ?LedgerEntry;

    /**
     * Percorre todas as carteiras em lotes por id, entregando o saldo gravado e o saldo calculado
     * do ledger lidos na mesma instrução SQL (sem hidratar models).
     *
     * @param  callable(list<WalletBalanceSnapshotDTO>): void  $callback
     */
    public function chunkByIdForReconciliation(int $chunkSize, callable $callback): void;
}
