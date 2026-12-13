<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

final readonly class WalletShard
{
    public function __construct(
        public int $walletId,
        public int $shardIndex,
        public int $balanceCents,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(Json::int($data, 'wallet_id'), Json::int($data, 'shard_index'), Json::int($data, 'balance_cents'));
    }
}
