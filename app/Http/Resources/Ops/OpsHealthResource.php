<?php

declare(strict_types=1);

namespace App\Http\Resources\Ops;

use App\DTOs\Ops\DatabaseConnectionStatusDTO;
use App\DTOs\Ops\OpsHealthDTO;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property OpsHealthDTO $resource
 */
final class OpsHealthResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $health = $this->resource;

        return [
            'status' => $health->isHealthy() ? 'ok' : 'degraded',
            'ledger_engine' => [
                'rust_ffi_loaded' => $health->rustFfiLoaded,
                'engine' => $health->engine,
                'hmac_key_version' => $health->hmacKeyVersion,
            ],
            'outbox' => [
                'pending' => $health->outboxPending,
                'failed' => $health->outboxFailed,
            ],
            'database' => [
                'connection' => $health->databaseConnection,
                'read_write_split' => $health->readWriteSplit,
                'write' => self::connection($health->databaseWrite),
                'read' => self::connection($health->databaseRead),
            ],
            'checked_at' => $health->checkedAt->toIso8601String(),
        ];
    }

    /**
     * @return array{ok: bool, latency_ms: float|null}
     */
    private static function connection(DatabaseConnectionStatusDTO $status): array
    {
        return ['ok' => $status->ok, 'latency_ms' => $status->latencyMs];
    }
}
