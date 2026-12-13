<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Enums\Finance\OutboxStatus;
use App\Jobs\Finance\DispatchOutboxWebhookJob;
use App\Models\OutboxWebhook;
use App\Repositories\Contracts\OutboxWebhookRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

final readonly class OutboxWebhookService
{
    public const int MAX_ATTEMPTS = 5;

    private const int BACKOFF_BASE_SECONDS = 60;

    /** Tempo que uma mensagem enfileirada fica reservada antes de poder ser despachada de novo. */
    private const int LEASE_SECONDS = 300;

    public function __construct(
        private OutboxWebhookRepositoryInterface $outboxRepository,
        private Http $http,
        private Dispatcher $bus,
        private Config $config,
        private LoggerInterface $logger,
    ) {}

    public function isConfigured(): bool
    {
        return $this->targetUrl() !== '' && $this->signingSecret() !== '';
    }

    /**
     * Reserva as mensagens vencidas e enfileira um job de entrega para cada uma.
     */
    public function dispatchDue(int $limit = 100): int
    {
        if (! $this->isConfigured()) {
            return 0;
        }

        $now = CarbonImmutable::now();
        $ids = DB::transaction(function () use ($now, $limit): array {
            $ids = $this->outboxRepository->lockDueIds($now, $limit);
            $this->outboxRepository->postpone($ids, $now->addSeconds(self::LEASE_SECONDS));

            return $ids;
        });

        foreach ($ids as $id) {
            $this->bus->dispatch(new DispatchOutboxWebhookJob($id));
        }

        return count($ids);
    }

    public function deliver(string $outboxId): void
    {
        $webhook = $this->outboxRepository->find($outboxId);
        if ($webhook === null || $webhook->status !== OutboxStatus::PENDING || ! $this->isConfigured()) {
            return;
        }

        $body = self::encode($webhook);
        $timestamp = (string) CarbonImmutable::now()->getTimestamp();

        try {
            $response = $this->http
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout($this->timeoutSeconds())
                ->withHeaders([
                    'X-Webhook-Signature' => hash_hmac('sha256', "{$timestamp}.{$body}", $this->signingSecret()),
                    'X-Webhook-Timestamp' => $timestamp,
                ])
                ->withBody($body, 'application/json')
                ->post($this->targetUrl());

            $error = $response->successful() ? null : "HTTP {$response->status()}";
        } catch (ConnectionException $e) {
            $error = 'Falha de conexão: '.$e->getMessage();
        }

        $now = CarbonImmutable::now();
        if ($error === null) {
            $this->outboxRepository->markDelivered($webhook, $now);

            return;
        }

        if ($webhook->attempts + 1 >= self::MAX_ATTEMPTS) {
            $this->outboxRepository->markFailed($webhook, $error);
            $this->logger->error('Webhook movido para dead letter após esgotar as tentativas.', [
                'outbox_id' => $webhook->id,
                'event_type' => $webhook->event_type->value,
                'error' => $error,
            ]);

            return;
        }

        // 1, 2, 4, 8 minutos entre as tentativas.
        $delay = self::BACKOFF_BASE_SECONDS * (2 ** $webhook->attempts);
        $this->outboxRepository->scheduleRetry($webhook, $error, $now->addSeconds($delay));
    }

    /**
     * Corpo idêntico em todas as tentativas; o receptor deduplica pelo "id".
     */
    private static function encode(OutboxWebhook $webhook): string
    {
        return json_encode([
            'id' => $webhook->id,
            'type' => $webhook->event_type->value,
            'created_at' => $webhook->created_at?->toIso8601String(),
            'data' => $webhook->payload,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function targetUrl(): string
    {
        $url = $this->config->get('finance.webhooks.target_url');

        return is_string($url) ? $url : '';
    }

    private function signingSecret(): string
    {
        $secret = $this->config->get('finance.webhooks.signing_secret');

        return is_string($secret) ? $secret : '';
    }

    private function timeoutSeconds(): int
    {
        $timeout = $this->config->get('finance.webhooks.timeout', 10);

        return is_int($timeout) && $timeout > 0 ? $timeout : 10;
    }
}
