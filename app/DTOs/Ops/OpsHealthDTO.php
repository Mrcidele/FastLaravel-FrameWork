<?php

declare(strict_types=1);

namespace App\DTOs\Ops;

use Carbon\CarbonImmutable;

final readonly class OpsHealthDTO
{
    public function __construct(
        public bool $rustFfiLoaded,
        public string $engine,
        public ?int $hmacKeyVersion,
        public int $outboxPending,
        public int $outboxFailed,
        public string $databaseConnection,
        public bool $readWriteSplit,
        public DatabaseConnectionStatusDTO $databaseWrite,
        public DatabaseConnectionStatusDTO $databaseRead,
        public CarbonImmutable $checkedAt,
    ) {}

    /**
     * O fallback PHP do motor é funcional e dead letters no outbox não impedem novas operações:
     * degradado é banco inacessível ou chave HMAC ativa sem configuração (appendLedgerEntry falharia).
     */
    public function isHealthy(): bool
    {
        return $this->databaseWrite->ok && $this->databaseRead->ok && $this->hmacKeyVersion !== null;
    }
}
