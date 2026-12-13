<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

final readonly class WalletShards
{
    /**
     * @param  list<WalletShard>  $shards
     */
    public function __construct(
        public int $walletId,
        public int $userId,
        public string $currency,
        public int $balanceCents,
        public int $consolidatedBalanceCents,
        public int $createdShards,
        public array $shards,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            walletId: Json::int($data, 'wallet_id'),
            userId: Json::int($data, 'user_id'),
            currency: Json::string($data, 'currency'),
            balanceCents: Json::int($data, 'balance_cents'),
            consolidatedBalanceCents: Json::int($data, 'consolidated_balance_cents'),
            createdShards: Json::int($data, 'created_shards'),
            shards: array_map(WalletShard::fromArray(...), Json::list($data, 'shards')),
        );
    }
}
