<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Finance\OutboxStatus;
use App\Enums\Finance\WebhookEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * attempts, delivered_at e last_error não são fillable: só mudam via OutboxWebhookRepository.
 *
 * @property string $id
 * @property WebhookEvent $event_type
 * @property array<string, mixed> $payload
 * @property OutboxStatus $status
 * @property int $attempts
 * @property CarbonImmutable|null $next_retry_at
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['event_type', 'aggregate_id', 'payload', 'status', 'next_retry_at'])]
class OutboxWebhook extends Model
{
    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event_type' => WebhookEvent::class,
            'payload' => 'array',
            'status' => OutboxStatus::class,
            'attempts' => 'int',
            'next_retry_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
