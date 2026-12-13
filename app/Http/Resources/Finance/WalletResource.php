<?php

declare(strict_types=1);

namespace App\Http\Resources\Finance;

use App\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property Wallet $resource
 */
final class WalletResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'balance_cents' => $this->resource->balance_cents,
            'currency' => $this->resource->currency,
        ];
    }
}
