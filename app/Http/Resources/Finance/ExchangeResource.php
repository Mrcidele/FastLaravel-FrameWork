<?php

declare(strict_types=1);

namespace App\Http\Resources\Finance;

use App\DTOs\Finance\ExchangeResultDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ExchangeResultDTO $resource
 */
final class ExchangeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'reference_id' => $this->resource->referenceId,
            'from_currency' => $this->resource->fromCurrency->value,
            'to_currency' => $this->resource->toCurrency->value,
            'amount_cents' => $this->resource->debit->amount_cents,
            'converted_cents' => $this->resource->credit->amount_cents,
            'rate_micros' => $this->resource->rateMicros,
            'from_balance_after_cents' => $this->resource->debit->balance_after_cents,
            'to_balance_after_cents' => $this->resource->credit->balance_after_cents,
            'exchanged_at' => $this->resource->debit->created_at?->toIso8601String(),
        ];
    }
}
