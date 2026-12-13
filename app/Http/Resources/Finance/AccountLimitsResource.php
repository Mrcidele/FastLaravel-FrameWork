<?php

declare(strict_types=1);

namespace App\Http\Resources\Finance;

use App\DTOs\Finance\AccountLimitsDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property AccountLimitsDTO $resource
 */
final class AccountLimitsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'daily_limit_cents' => $this->resource->dailyLimitCents,
            'nightly_limit_cents' => $this->resource->nightlyLimitCents,
            'single_tx_limit_cents' => $this->resource->singleTxLimitCents,
            'pending' => [
                'daily_limit_cents' => $this->resource->pendingDailyLimitCents,
                'nightly_limit_cents' => $this->resource->pendingNightlyLimitCents,
                'single_tx_limit_cents' => $this->resource->pendingSingleTxLimitCents,
                'effective_at' => $this->resource->effectiveAt?->toIso8601String(),
            ],
        ];
    }
}
