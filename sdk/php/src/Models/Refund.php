<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

final readonly class Refund
{
    public function __construct(
        public string $referenceId,
        public string $refundReferenceId,
        public string $status,
        public int $amountCents,
        public int $balanceAfterCents,
        public ?string $refundedAt,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            referenceId: Json::string($data, 'reference_id'),
            refundReferenceId: Json::string($data, 'refund_reference_id'),
            status: Json::string($data, 'status'),
            amountCents: Json::int($data, 'amount_cents'),
            balanceAfterCents: Json::int($data, 'balance_after_cents'),
            refundedAt: Json::nullableString($data, 'refunded_at'),
        );
    }
}
