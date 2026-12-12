<?php

declare(strict_types=1);

namespace App\Http\Resources\Finance;

use App\DTOs\Finance\RefundResultDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property RefundResultDTO $resource
 */
final class RefundResource extends JsonResource
{
    /**
     * Expõe apenas o saldo de quem estornou (o remetente original), nunca o do destinatário.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'reference_id' => $this->resource->transfer->reference_id,
            'refund_reference_id' => $this->resource->refundReferenceId,
            'status' => $this->resource->transfer->status->value,
            'amount_cents' => $this->resource->transfer->amount_cents,
            'balance_after_cents' => $this->resource->credit->balance_after_cents,
            'refunded_at' => $this->resource->transfer->refunded_at?->toIso8601String(),
        ];
    }
}
