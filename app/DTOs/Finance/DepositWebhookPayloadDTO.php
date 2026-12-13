<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Contracts\Finance\WebhookPayload;

final readonly class DepositWebhookPayloadDTO implements WebhookPayload
{
    public function __construct(
        public string $referenceId,
        public string $externalTransactionId,
        public int $userId,
        public int $amountCents,
        public string $currency,
        public string $occurredAt,
    ) {}

    public function aggregateId(): string
    {
        return $this->referenceId;
    }

    public function toArray(): array
    {
        return [
            'reference_id' => $this->referenceId,
            'external_transaction_id' => $this->externalTransactionId,
            'user_id' => $this->userId,
            'amount_cents' => $this->amountCents,
            'currency' => $this->currency,
            'status' => 'completed',
            'occurred_at' => $this->occurredAt,
        ];
    }
}
