<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

use InvalidArgumentException;

/**
 * Destino por id (`toUser()`) ou por chave e-mail/telefone (`toKey()`), nunca os dois.
 */
final readonly class TransferInput
{
    private function __construct(
        public ?int $toUserId,
        public ?string $toKey,
        public int $amountCents,
        public string $description,
    ) {
        if ($amountCents < 1) {
            throw new InvalidArgumentException('amountCents deve ser >= 1.');
        }
    }

    public static function toUser(int $userId, int $amountCents, string $description): self
    {
        return new self($userId, null, $amountCents, $description);
    }

    public static function toKey(string $key, int $amountCents, string $description): self
    {
        return new self(null, $key, $amountCents, $description);
    }

    /**
     * @return array<string, int|string>
     */
    public function toPayload(): array
    {
        $recipient = $this->toKey !== null ? ['to_key' => $this->toKey] : ['to_user_id' => (int) $this->toUserId];

        return [...$recipient, 'amount_cents' => $this->amountCents, 'description' => $this->description];
    }
}
