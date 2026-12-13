<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Contracts\Finance\WebhookPayload;
use App\Enums\Finance\OutboxStatus;
use App\Enums\Finance\WebhookEvent;
use App\Models\OutboxWebhook;
use Carbon\CarbonImmutable;

interface OutboxWebhookRepositoryInterface
{
    /**
     * Grava a mensagem como pendente; deve rodar na mesma transação que altera o agregado.
     */
    public function enqueue(WebhookEvent $event, WebhookPayload $payload, CarbonImmutable $now): OutboxWebhook;

    public function find(string $id): ?OutboxWebhook;

    public function countByStatus(OutboxStatus $status): int;

    /**
     * Trava (deve rodar dentro de transação) e retorna os ids pendentes com next_retry_at vencido.
     *
     * @return list<string>
     */
    public function lockDueIds(CarbonImmutable $now, int $limit): array;

    /**
     * @param  list<string>  $ids
     */
    public function postpone(array $ids, CarbonImmutable $until): void;

    public function markDelivered(OutboxWebhook $webhook, CarbonImmutable $at): void;

    public function scheduleRetry(OutboxWebhook $webhook, string $error, CarbonImmutable $nextRetryAt): void;

    public function markFailed(OutboxWebhook $webhook, string $error): void;
}
