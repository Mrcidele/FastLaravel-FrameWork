<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

use InvalidArgumentException;

final readonly class WithdrawalInput
{
    public function __construct(
        public int $amountCents,
        /** Chave Pix ou conta de destino. */
        public string $destination,
    ) {
        if ($amountCents < 1) {
            throw new InvalidArgumentException('amountCents deve ser >= 1.');
        }
    }

    /**
     * @return array<string, int|string>
     */
    public function toPayload(): array
    {
        return ['amount_cents' => $this->amountCents, 'destination' => $this->destination];
    }
}
