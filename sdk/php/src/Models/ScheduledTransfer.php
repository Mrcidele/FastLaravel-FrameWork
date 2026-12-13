<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

final readonly class ScheduledTransfer
{
    public function __construct(
        public string $id,
        public ?int $toUserId,
        public int $amountCents,
        public string $currency,
        public string $recurrence,
        public string $nextRunAt,
        /** scheduled, completed ou cancelled */
        public string $status,
        public ?string $lastError,
        public ?string $createdAt,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: Json::string($data, 'id'),
            toUserId: Json::nullableInt($data, 'to_user_id'),
            amountCents: Json::int($data, 'amount_cents'),
            currency: Json::string($data, 'currency'),
            recurrence: Json::string($data, 'recurrence'),
            nextRunAt: Json::string($data, 'next_run_at'),
            status: Json::string($data, 'status'),
            lastError: Json::nullableString($data, 'last_error'),
            createdAt: Json::nullableString($data, 'created_at'),
        );
    }
}
