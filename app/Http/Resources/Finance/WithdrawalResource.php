<?php

declare(strict_types=1);

namespace App\Http\Resources\Finance;

use App\DTOs\Finance\WithdrawalResultDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property WithdrawalResultDTO $resource
 */
final class WithdrawalResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'reference_id' => $this->resource->referenceId,
            'amount_cents' => $this->resource->debit->amount_cents,
            'currency' => $this->resource->currency,
            'status' => 'pending',
            'balance_after_cents' => $this->resource->debit->balance_after_cents,
            'requested_at' => $this->resource->debit->created_at?->toIso8601String(),
        ];
    }
}
