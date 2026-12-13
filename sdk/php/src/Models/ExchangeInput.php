<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

use InvalidArgumentException;

final readonly class ExchangeInput
{
    public function __construct(
        public string $fromCurrency,
        public string $toCurrency,
        public int $amountCents,
        /** Taxa × 1.000.000 (inteiro): 0,181818 → 181818. */
        public int $rateMicros,
    ) {
        if ($amountCents < 1 || $rateMicros < 1) {
            throw new InvalidArgumentException('amountCents e rateMicros devem ser >= 1.');
        }
    }

    /**
     * @return array<string, int|string>
     */
    public function toPayload(): array
    {
        return [
            'from_currency' => $this->fromCurrency,
            'to_currency' => $this->toCurrency,
            'amount_cents' => $this->amountCents,
            'rate_micros' => $this->rateMicros,
        ];
    }
}
