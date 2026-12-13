<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Finance\LedgerChainEntryDTO;
use App\DTOs\Finance\WalletBalanceSnapshotDTO;
use App\Enums\Finance\EntryType;
use App\Models\LedgerEntry;
use App\Models\Wallet;
use Illuminate\Contracts\Pagination\CursorPaginator;

interface WalletRepositoryInterface
{
    public function findByUserIdForUpdate(int $userId): ?Wallet;

    /**
     * Leitura sem trava (pode ir para a réplica de leitura).
     */
    public function findByUserId(int $userId): ?Wallet;

    /**
     * Extrato da carteira do mais recente para o mais antigo, paginado por cursor (id desc).
     *
     * @return CursorPaginator<int, LedgerEntry>
     */
    public function paginateLedgerEntries(int $walletId, ?EntryType $type = null, int $perPage = 25, ?string $cursor = null): CursorPaginator;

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
     * Cria o lançamento imutável, assinado com HMAC encadeado ao anterior da carteira, e atualiza
     * saldo e âncora da cadeia (deve rodar dentro de transação, com a carteira travada).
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

    /**
     * Percorre em ordem de id os lançamentos da carteira até $upToEntryId (inclusive).
     * O callback devolve false para interromper.
     *
     * @param  callable(list<LedgerChainEntryDTO>): bool  $callback
     */
    public function chunkLedgerChain(int $walletId, int $upToEntryId, int $chunkSize, callable $callback): void;
}
