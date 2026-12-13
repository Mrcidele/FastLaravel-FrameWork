<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Enums\Finance\PaymentStatus;

final readonly class TransferWebhookPayloadDTO
{
    public function __construct(
        public string $referenceId,
        public int $fromUserId,
        public int $toUserId,
        public int $amountCents,
        public string $currency,
        public PaymentStatus $status,
        public string $occurredAt,
        public ?string $refundReferenceId = null,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'reference_id' => $this->referenceId,
            'from_user_id' => $this->fromUserId,
            'to_user_id' => $this->toUserId,
            'amount_cents' => $this->amountCents,
            'currency' => $this->currency,
            'status' => $this->status->value,
            'refund_reference_id' => $this->refundReferenceId,
            'occurred_at' => $this->occurredAt,
        ];
    }
}
