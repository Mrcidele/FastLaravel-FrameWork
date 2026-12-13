<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

final readonly class Exchange
{
    public function __construct(
        public string $referenceId,
        public string $fromCurrency,
        public string $toCurrency,
        public int $amountCents,
        public int $convertedCents,
        public int $rateMicros,
        public int $fromBalanceAfterCents,
        public int $toBalanceAfterCents,
        public ?string $exchangedAt,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            referenceId: Json::string($data, 'reference_id'),
            fromCurrency: Json::string($data, 'from_currency'),
            toCurrency: Json::string($data, 'to_currency'),
            amountCents: Json::int($data, 'amount_cents'),
            convertedCents: Json::int($data, 'converted_cents'),
            rateMicros: Json::int($data, 'rate_micros'),
            fromBalanceAfterCents: Json::int($data, 'from_balance_after_cents'),
            toBalanceAfterCents: Json::int($data, 'to_balance_after_cents'),
            exchangedAt: Json::nullableString($data, 'exchanged_at'),
        );
    }
}
