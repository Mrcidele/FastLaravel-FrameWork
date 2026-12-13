<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\DTOs\Ops\OpsHealthDTO;
use App\Enums\Finance\OutboxStatus;
use App\Repositories\Contracts\DatabaseHealthRepositoryInterface;
use App\Repositories\Contracts\OutboxWebhookRepositoryInterface;
use App\Services\Rust\RustLedgerBridge;
use Carbon\CarbonImmutable;
use Throwable;

final readonly class OpsHealthService
{
    public function __construct(
        private RustLedgerBridge $bridge,
        private OutboxWebhookRepositoryInterface $outboxRepository,
        private DatabaseHealthRepositoryInterface $databaseHealth,
    ) {}

    public function check(): OpsHealthDTO
    {
        $write = $this->databaseHealth->probe(write: true);
        $read = $this->databaseHealth->probe(write: false);

        return new OpsHealthDTO(
            rustFfiLoaded: $this->bridge->isNative(),
            engine: $this->bridge->engine(),
            hmacKeyVersion: $this->activeKeyVersion(),
            outboxPending: $write->ok ? $this->outboxRepository->countByStatus(OutboxStatus::PENDING) : 0,
            outboxFailed: $write->ok ? $this->outboxRepository->countByStatus(OutboxStatus::FAILED) : 0,
            databaseConnection: $this->databaseHealth->connectionName(),
            readWriteSplit: $this->databaseHealth->hasReadWriteSplit(),
            databaseWrite: $write,
            databaseRead: $read,
            checkedAt: CarbonImmutable::now(),
        );
    }

    private function activeKeyVersion(): ?int
    {
        try {
            return $this->bridge->currentKeyVersion();
        } catch (Throwable) {
            return null; // Versão ativa sem chave configurada: novos lançamentos falhariam.
        }
    }
}
