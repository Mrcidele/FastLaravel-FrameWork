<?php

declare(strict_types=1);

namespace App\Http\Resources\Finance;

use App\DTOs\Finance\DepositResultDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resposta ao provedor: confirma o crédito sem expor saldo nem dados do usuário.
 *
 * @property DepositResultDTO $resource
 */
final class DepositResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'reference_id' => $this->resource->referenceId,
            'external_transaction_id' => $this->resource->externalTransactionId,
            'amount_cents' => $this->resource->credit->amount_cents,
            'currency' => $this->resource->currency,
            'status' => 'completed',
            'created_at' => $this->resource->credit->created_at?->toIso8601String(),
        ];
    }
}
