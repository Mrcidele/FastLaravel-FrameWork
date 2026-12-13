<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Http\Requests\Finance\ProcessDepositRequest;

final readonly class ProcessDepositDTO
{
    public function __construct(
        public string $externalTransactionId,
        public int $userId,
        public int $amountCents,
        public string $currency,
    ) {}

    public static function fromRequest(ProcessDepositRequest $request): self
    {
        /** @var array{external_transaction_id: string, user_id: int|string, amount_cents: int|string, currency: string} $data */
        $data = $request->validated();

        return new self(
            externalTransactionId: $data['external_transaction_id'],
            userId: (int) $data['user_id'],
            amountCents: (int) $data['amount_cents'],
            currency: $data['currency'],
        );
    }

    public function idempotencyKey(): string
    {
        return 'deposit:'.$this->externalTransactionId;
    }
}
