<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Models\AccountLimit;
use Carbon\CarbonImmutable;

/**
 * Limites de um usuário: os vigentes e os aumentos pendentes (válidos a partir de effectiveAt).
 */
final readonly class AccountLimitsDTO
{
    public const int DEFAULT_DAILY_CENTS = 500_000;

    public const int DEFAULT_NIGHTLY_CENTS = 100_000;

    public const int DEFAULT_SINGLE_TX_CENTS = 200_000;

    public function __construct(
        public int $dailyLimitCents,
        public int $nightlyLimitCents,
        public int $singleTxLimitCents,
        public ?int $pendingDailyLimitCents = null,
        public ?int $pendingNightlyLimitCents = null,
        public ?int $pendingSingleTxLimitCents = null,
        public ?CarbonImmutable $effectiveAt = null,
    ) {}

    public static function defaults(): self
    {
        return new self(self::DEFAULT_DAILY_CENTS, self::DEFAULT_NIGHTLY_CENTS, self::DEFAULT_SINGLE_TX_CENTS);
    }

    public static function fromModel(AccountLimit $limit): self
    {
        return new self(
            $limit->daily_limit_cents,
            $limit->nightly_limit_cents,
            $limit->single_tx_limit_cents,
            $limit->pending_daily_limit_cents,
            $limit->pending_nightly_limit_cents,
            $limit->pending_single_tx_limit_cents,
            $limit->effective_at,
        );
    }

    public function hasPending(): bool
    {
        return $this->pendingDailyLimitCents !== null
            || $this->pendingNightlyLimitCents !== null
            || $this->pendingSingleTxLimitCents !== null;
    }

    /**
     * Com a carência vencida, os aumentos pendentes passam a valer.
     */
    public function matured(CarbonImmutable $now): self
    {
        if (! $this->hasPending() || $this->effectiveAt === null || $this->effectiveAt->greaterThan($now)) {
            return $this;
        }

        return new self(
            $this->pendingDailyLimitCents ?? $this->dailyLimitCents,
            $this->pendingNightlyLimitCents ?? $this->nightlyLimitCents,
            $this->pendingSingleTxLimitCents ?? $this->singleTxLimitCents,
        );
    }
}
