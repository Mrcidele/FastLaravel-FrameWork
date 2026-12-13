<?php

declare(strict_types=1);

namespace App\Http\Resources\Finance;

use App\Models\LedgerEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Hash da cadeia, versão da chave e Idempotency-Key ficam de fora.
 *
 * @property LedgerEntry $resource
 */
final class LedgerEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'reference_id' => $this->resource->reference_id,
            'type' => $this->resource->type->value,
            'amount_cents' => $this->resource->amount_cents,
            'balance_after_cents' => $this->resource->balance_after_cents,
            'description' => $this->resource->description,
            'created_at' => $this->resource->created_at?->toIso8601String(),
        ];
    }
}
