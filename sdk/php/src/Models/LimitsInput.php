<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

use InvalidArgumentException;

/**
 * Campo nulo = limite não alterado. Redução vale na hora; aumento só após 24h.
 */
final readonly class LimitsInput
{
    public function __construct(
        public ?int $dailyLimitCents = null,
        public ?int $nightlyLimitCents = null,
        public ?int $singleTxLimitCents = null,
    ) {
        if ($dailyLimitCents === null && $nightlyLimitCents === null && $singleTxLimitCents === null) {
            throw new InvalidArgumentException('Informe ao menos um limite.');
        }
        foreach ([$dailyLimitCents, $nightlyLimitCents, $singleTxLimitCents] as $value) {
            if ($value !== null && $value < 0) {
                throw new InvalidArgumentException('Limites devem ser >= 0.');
            }
        }
    }

    /**
     * @return array<string, int|string>
     */
    public function toPayload(): array
    {
        return array_filter([
            'daily_limit_cents' => $this->dailyLimitCents,
            'nightly_limit_cents' => $this->nightlyLimitCents,
            'single_tx_limit_cents' => $this->singleTxLimitCents,
        ], static fn (?int $value): bool => $value !== null);
    }
}
