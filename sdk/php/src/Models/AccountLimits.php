<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

final readonly class AccountLimits
{
    public function __construct(
        public int $dailyLimitCents,
        public int $nightlyLimitCents,
        public int $singleTxLimitCents,
        public ?int $pendingDailyLimitCents,
        public ?int $pendingNightlyLimitCents,
        public ?int $pendingSingleTxLimitCents,
        public ?string $effectiveAt,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $pending = Json::object($data, 'pending');

        return new self(
            dailyLimitCents: Json::int($data, 'daily_limit_cents'),
            nightlyLimitCents: Json::int($data, 'nightly_limit_cents'),
            singleTxLimitCents: Json::int($data, 'single_tx_limit_cents'),
            pendingDailyLimitCents: Json::nullableInt($pending, 'daily_limit_cents'),
            pendingNightlyLimitCents: Json::nullableInt($pending, 'nightly_limit_cents'),
            pendingSingleTxLimitCents: Json::nullableInt($pending, 'single_tx_limit_cents'),
            effectiveAt: Json::nullableString($pending, 'effective_at'),
        );
    }
}
