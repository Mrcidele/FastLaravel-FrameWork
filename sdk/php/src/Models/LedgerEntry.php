<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

use FastLaravel\LedgerSdk\Exceptions\UnexpectedResponseException;

final readonly class LedgerEntry
{
    public function __construct(
        public string $referenceId,
        public EntryType $type,
        public int $amountCents,
        public int $balanceAfterCents,
        public ?string $description,
        public ?string $createdAt,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            referenceId: Json::string($data, 'reference_id'),
            type: EntryType::tryFrom(Json::string($data, 'type'))
                ?? throw new UnexpectedResponseException('Campo "type" fora de credit|debit.', 0),
            amountCents: Json::int($data, 'amount_cents'),
            balanceAfterCents: Json::int($data, 'balance_after_cents'),
            description: Json::nullableString($data, 'description'),
            createdAt: Json::nullableString($data, 'created_at'),
        );
    }
}
