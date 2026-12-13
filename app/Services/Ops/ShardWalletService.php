<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\DTOs\Ops\ShardWalletDTO;
use App\DTOs\Ops\WalletShardsDTO;
use App\Exceptions\Finance\InvalidShardingException;
use App\Models\Wallet;
use App\Repositories\Contracts\WalletRepositoryInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Divide uma hot-wallet em N sub-carteiras (shards) que passam a receber os créditos, sorteados a cada
 * transferência/depósito. Idempotente: completa até N shards (shard_index 1..N) e nunca remove nenhum.
 */
final readonly class ShardWalletService
{
    public function __construct(
        private WalletRepositoryInterface $walletRepository,
    ) {}

    public function execute(ShardWalletDTO $dto): WalletShardsDTO
    {
        return DB::transaction(function () use ($dto): WalletShardsDTO {
            // Travar a principal serializa duas chamadas simultâneas para a mesma carteira.
            $wallet = $this->walletRepository->findByIdForUpdate($dto->walletId)
                ?? throw (new ModelNotFoundException)->setModel(Wallet::class, [$dto->walletId]);

            if ($wallet->parent_wallet_id !== null) {
                throw new InvalidShardingException('Um shard não pode ser dividido em shards.');
            }

            $existing = count($this->walletRepository->findShards($wallet->id));
            for ($index = $existing + 1; $index <= $dto->shards; $index++) {
                $this->walletRepository->createShard($wallet, $index);
            }

            return new WalletShardsDTO(
                $wallet,
                $this->walletRepository->findShards($wallet->id),
                max(0, $dto->shards - $existing),
                $this->walletRepository->consolidatedBalance($wallet->id),
            );
        });
    }
}
