<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

final readonly class Wallet
{
    public function __construct(
        public int $balanceCents,
        public string $currency,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(Json::int($data, 'balance_cents'), Json::string($data, 'currency'));
    }
}
