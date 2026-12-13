<?php

declare(strict_types=1);

namespace App\Http\Resources\Finance;

use App\DTOs\Finance\WalletSummaryDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property WalletSummaryDTO $resource
 */
final class WalletResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'balance_cents' => $this->resource->balanceCents,
            'currency' => $this->resource->currency,
        ];
    }
}
