<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Contracts\Finance\WebhookPayload;

final readonly class ExchangeWebhookPayloadDTO implements WebhookPayload
{
    public function __construct(
        public string $referenceId,
        public int $userId,
        public string $fromCurrency,
        public string $toCurrency,
        public int $amountCents,
        public int $convertedCents,
        public int $rateMicros,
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
            'from_currency' => $this->fromCurrency,
            'to_currency' => $this->toCurrency,
            'amount_cents' => $this->amountCents,
            'converted_cents' => $this->convertedCents,
            'rate_micros' => $this->rateMicros,
            'occurred_at' => $this->occurredAt,
        ];
    }
}
