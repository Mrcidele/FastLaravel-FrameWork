<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Contracts\Finance\WebhookPayload;

final readonly class WithdrawalWebhookPayloadDTO implements WebhookPayload
{
    public function __construct(
        public string $referenceId,
        public int $userId,
        public int $amountCents,
        public string $currency,
        public string $destination,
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
            'user_id' => $this->userId,
            'amount_cents' => $this->amountCents,
            'currency' => $this->currency,
            'destination' => $this->destination,
            'status' => 'pending',
            'occurred_at' => $this->occurredAt,
        ];
    }
}
