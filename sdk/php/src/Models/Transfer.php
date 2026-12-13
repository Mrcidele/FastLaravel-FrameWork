<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

final readonly class Transfer
{
    public function __construct(
        public string $referenceId,
        public int $fromUserId,
        /** Presente quando o destino foi informado por id. */
        public ?int $toUserId,
        /** Presente quando o destino foi informado por chave (valor normalizado pelo servidor). */
        public ?string $toKey,
        public int $amountCents,
        public string $description,
        /** Saldo do remetente após o débito. */
        public int $balanceAfterCents,
        public ?string $createdAt,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            referenceId: Json::string($data, 'reference_id'),
            fromUserId: Json::int($data, 'from_user_id'),
            toUserId: Json::nullableInt($data, 'to_user_id'),
            toKey: Json::nullableString($data, 'to_key'),
            amountCents: Json::int($data, 'amount_cents'),
            description: Json::string($data, 'description'),
            balanceAfterCents: Json::int($data, 'balance_after_cents'),
            createdAt: Json::nullableString($data, 'created_at'),
        );
    }
}
