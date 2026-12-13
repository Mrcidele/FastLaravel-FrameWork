<?php

declare(strict_types=1);

namespace App\DTOs\Ops;

use App\Models\Wallet;

final readonly class WalletShardsDTO
{
    /**
     * @param  list<Wallet>  $shards  em ordem de shard_index
     */
    public function __construct(
        public Wallet $wallet,
        public array $shards,
        public int $createdCount,
        public int $consolidatedBalanceCents,
    ) {}
}
