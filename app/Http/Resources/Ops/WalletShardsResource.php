<?php

declare(strict_types=1);

namespace App\Http\Resources\Ops;

use App\DTOs\Ops\WalletShardsDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property WalletShardsDTO $resource
 */
final class WalletShardsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $wallet = $this->resource->wallet;

        return [
            'wallet_id' => $wallet->id,
            'user_id' => $wallet->user_id,
            'currency' => $wallet->currency,
            'balance_cents' => $wallet->balance_cents,
            'consolidated_balance_cents' => $this->resource->consolidatedBalanceCents,
            'created_shards' => $this->resource->createdCount,
            'shards' => array_map(static fn ($shard): array => [
                'wallet_id' => $shard->id,
                'shard_index' => $shard->shard_index,
                'balance_cents' => $shard->balance_cents,
            ], $this->resource->shards),
        ];
    }
}
