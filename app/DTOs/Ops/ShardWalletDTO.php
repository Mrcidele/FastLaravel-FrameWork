<?php

declare(strict_types=1);

namespace App\DTOs\Ops;

use App\Http\Requests\Ops\ShardWalletRequest;

final readonly class ShardWalletDTO
{
    public function __construct(
        public int $walletId,
        public int $shards,
    ) {}

    public static function fromRequest(ShardWalletRequest $request): self
    {
        /** @var array{wallet_id: int|string, shards: int|string} $data */
        $data = $request->validated();

        return new self(walletId: (int) $data['wallet_id'], shards: (int) $data['shards']);
    }
}
