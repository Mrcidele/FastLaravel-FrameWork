<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Contracts\Finance\WebhookPayload;
use App\Enums\Finance\OutboxStatus;
use App\Enums\Finance\WebhookEvent;
use App\Models\OutboxWebhook;
use App\Repositories\Contracts\OutboxWebhookRepositoryInterface;
use Carbon\CarbonImmutable;

final readonly class EloquentOutboxWebhookRepository implements OutboxWebhookRepositoryInterface
{
    public function __construct(
        private OutboxWebhook $model,
    ) {}

    public function enqueue(WebhookEvent $event, WebhookPayload $payload, CarbonImmutable $now): OutboxWebhook
    {
        return $this->model->newQuery()->create([
            'event_type' => $event,
            'aggregate_id' => $payload->aggregateId(),
            'payload' => $payload->toArray(),
            'status' => OutboxStatus::PENDING,
            'next_retry_at' => $now,
        ]);
    }

    public function find(string $id): ?OutboxWebhook
    {
        return $this->model->newQuery()->find($id);
    }

    public function countByStatus(OutboxStatus $status): int
    {
        return $this->model->newQuery()->where('status', $status)->count();
    }

    public function lockDueIds(CarbonImmutable $now, int $limit): array
    {
        /** @var list<string> */
        return $this->model->newQuery()
            ->where('status', OutboxStatus::PENDING)
            ->where('next_retry_at', '<=', $now)
            ->orderBy('next_retry_at')
            ->limit($limit)
            ->lockForUpdate()
            ->pluck('id')
            ->all();
    }

    public function postpone(array $ids, CarbonImmutable $until): void
    {
        if ($ids === []) {
            return;
        }

        $this->model->newQuery()
            ->whereKey($ids)
            ->where('status', OutboxStatus::PENDING)
            ->update(['next_retry_at' => $until]);
    }

    public function markDelivered(OutboxWebhook $webhook, CarbonImmutable $at): void
    {
        $webhook->status = OutboxStatus::DELIVERED;
        $webhook->attempts++;
        $webhook->delivered_at = $at;
        $webhook->next_retry_at = null;
        $webhook->last_error = null;
        $webhook->save();
    }

    public function scheduleRetry(OutboxWebhook $webhook, string $error, CarbonImmutable $nextRetryAt): void
    {
        $webhook->attempts++;
        $webhook->next_retry_at = $nextRetryAt;
        $webhook->last_error = $error;
        $webhook->save();
    }

    public function markFailed(OutboxWebhook $webhook, string $error): void
    {
        $webhook->status = OutboxStatus::FAILED;
        $webhook->attempts++;
        $webhook->next_retry_at = null;
        $webhook->last_error = $error;
        $webhook->save();
    }
}
