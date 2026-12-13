<?php

declare(strict_types=1);

namespace App\Jobs\Finance;

use App\Services\Finance\OutboxWebhookService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * As novas tentativas são agendadas no próprio outbox (next_retry_at), não pela fila.
 */
final class DispatchOutboxWebhookJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(
        public readonly string $outboxId,
    ) {}

    public function uniqueId(): string
    {
        return $this->outboxId;
    }

    public function handle(OutboxWebhookService $service): void
    {
        $service->deliver($this->outboxId);
    }
}
