<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

final readonly class Withdrawal
{
    public function __construct(
        public string $referenceId,
        public int $amountCents,
        public string $currency,
        public string $status,
        public int $balanceAfterCents,
        public ?string $requestedAt,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            referenceId: Json::string($data, 'reference_id'),
            amountCents: Json::int($data, 'amount_cents'),
            currency: Json::string($data, 'currency'),
            status: Json::string($data, 'status'),
            balanceAfterCents: Json::int($data, 'balance_after_cents'),
            requestedAt: Json::nullableString($data, 'requested_at'),
        );
    }
}
