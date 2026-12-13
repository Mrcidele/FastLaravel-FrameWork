<?php

declare(strict_types=1);

namespace App\Http\Resources\Finance;

use App\Models\ScheduledTransfer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ids de carteira ficam de fora: o destinatário aparece pelo usuário. Exige a relação toWallet carregada.
 *
 * @property ScheduledTransfer $resource
 */
final class ScheduledTransferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'to_user_id' => $this->resource->toWallet?->user_id,
            'amount_cents' => $this->resource->amount_cents,
            'currency' => $this->resource->currency,
            'recurrence' => $this->resource->recurrence->value,
            'next_run_at' => $this->resource->next_run_at->toIso8601String(),
            'status' => $this->resource->status->value,
            'last_error' => $this->resource->last_error,
            'created_at' => $this->resource->created_at?->toIso8601String(),
        ];
    }
}
