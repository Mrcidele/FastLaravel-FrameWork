<?php

declare(strict_types=1);

namespace App\Contracts\Finance;

/**
 * Payload de evento gravado no outbox_webhooks (vai em "data" do webhook).
 */
interface WebhookPayload
{
    /** UUID do agregado (ex.: reference_id da transferência, do depósito ou do saque). */
    public function aggregateId(): string;

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array;
}
