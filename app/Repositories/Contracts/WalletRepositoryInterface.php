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
    /**
     * Carteira principal do usuário (a mais antiga, criada no cadastro) ou, com $currency, a carteira
     * nessa moeda; travada com lockForUpdate. Nunca devolve shards.
     */
    public function findByUserIdForUpdate(int $userId, ?string $currency = null): ?Wallet;

    /**
     * Carteira principal do usuário (a mais antiga), sem trava (pode ir para a réplica de leitura).
     */
    public function findByUserId(int $userId): ?Wallet;

    /**
     * Trava as carteiras do usuário nas moedas pedidas, sempre em ordem crescente de wallets.id.
     *
     * @param  list<string>  $currencies
     * @return array<string, Wallet> indexado pela moeda
     */
    public function findByUserIdAndCurrenciesForUpdate(int $userId, array $currencies): array;

    /**
     * Soma do saldo da carteira e de todos os seus shards, numa única instrução SQL.
     */
    public function consolidatedBalance(int $walletId): int;

    /**
     * Destino de um crédito para a carteira do usuário na moeda: um shard sorteado com random_int se a
     * carteira tiver shards (a linha da principal não é travada), senão a própria carteira; travado.
     */
    public function findCreditTargetForUpdate(int $userId, string $currency): ?Wallet;

    /**
     * Transferência: carteira principal do remetente e destino de crédito do destinatário (shard sorteado
     * se houver), travados juntos em ordem crescente de (user_id, id).
     *
     * @return array{from: ?Wallet, to: ?Wallet}
     */
    public function findTransferWalletsForUpdate(int $fromUserId, int $toUserId): array;

    /**
     * Trava as carteiras pelos ids, sempre em ordem crescente de (user_id, id) (previne deadlock cruzado).
     *
     * @param  list<int>  $walletIds
     * @return array<int, Wallet> indexado por id, na ordem de travamento
     */
    public function lockInOrder(array $walletIds): array;

    public function findByIdForUpdate(int $walletId): ?Wallet;

    /**
     * @return list<Wallet> em ordem de shard_index
     */
    public function findShards(int $parentWalletId): array;

    /**
     * Cria a sub-carteira $shardIndex (saldo zero, mesmo usuário e moeda) da carteira principal.
     */
    public function createShard(Wallet $parent, int $shardIndex): Wallet;

    /**
     * Extrato da carteira e dos seus shards, do mais recente para o mais antigo, paginado por cursor (id desc).
     *
     * @return CursorPaginator<int, LedgerEntry>
     */
    public function paginateLedgerEntries(int $walletId, ?EntryType $type = null, int $perPage = 25, ?string $cursor = null): CursorPaginator;

    /**
     * Idempotente: devolve a carteira do usuário nessa moeda ou cria uma com saldo zero
     * (wasRecentlyCreated indica se foi criada agora).
     */
    public function firstOrCreateForUser(int $userId, string $currency): Wallet;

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
