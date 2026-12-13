<?php

declare(strict_types=1);

namespace App\Http\Resources\Finance;

use App\DTOs\Finance\TransferResultDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property TransferResultDTO $resource
 */
final class TransferResource extends JsonResource
{
    /**
     * Expõe apenas dados do remetente; o saldo do destinatário nunca sai na resposta, e na transferência
     * por chave nem o id interno dele.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'reference_id' => $this->resource->referenceId,
            'from_user_id' => $this->resource->fromUserId,
            'to_user_id' => $this->when($this->resource->toKey === null, $this->resource->toUserId),
            'to_key' => $this->when($this->resource->toKey !== null, $this->resource->toKey),
            'amount_cents' => $this->resource->debit->amount_cents,
            'description' => $this->resource->debit->description,
            'balance_after_cents' => $this->resource->debit->balance_after_cents,
            'created_at' => $this->resource->debit->created_at?->toIso8601String(),
        ];
    }
}
