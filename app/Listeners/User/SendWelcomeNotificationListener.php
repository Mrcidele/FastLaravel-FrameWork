<?php

declare(strict_types=1);

namespace App\Listeners\User;

use App\Events\User\UserRegistered;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Queue\ShouldQueue;
use LogicException;
use Psr\Log\LoggerInterface;

final readonly class SendWelcomeNotificationListener implements ShouldQueue
{
    private const int IDEMPOTENCY_TTL_SECONDS = 86400;

    public function __construct(
        private CacheRepository $cache,
        private LoggerInterface $logger,
    ) {}

    public function handle(UserRegistered $event): void
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            throw new LogicException('O cache store configurado não suporta locks atômicos.');
        }

        // O lock não é liberado de propósito: funciona como marcador "já enviado" durante o TTL.
        if (! $store->lock("welcome_sent:{$event->user->id}", self::IDEMPOTENCY_TTL_SECONDS)->get()) {
            return;
        }

        $this->logger->info('welcome_notification_dispatched', [
            'user_id' => $event->user->id,
        ]);
    }
}
