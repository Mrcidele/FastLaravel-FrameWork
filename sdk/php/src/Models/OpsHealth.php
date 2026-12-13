<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

final readonly class OpsHealth
{
    public function __construct(
        public string $status,
        public bool $rustFfiLoaded,
        public string $engine,
        public ?int $hmacKeyVersion,
        public int $outboxPending,
        public int $outboxFailed,
        public string $databaseConnection,
        public bool $readWriteSplit,
        public bool $databaseWriteOk,
        public bool $databaseReadOk,
        public string $checkedAt,
    ) {}

    public function isDegraded(): bool
    {
        return $this->status !== 'ok';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $engine = Json::object($data, 'ledger_engine');
        $outbox = Json::object($data, 'outbox');
        $database = Json::object($data, 'database');

        return new self(
            status: Json::string($data, 'status'),
            rustFfiLoaded: Json::bool($engine, 'rust_ffi_loaded'),
            engine: Json::string($engine, 'engine'),
            hmacKeyVersion: Json::nullableInt($engine, 'hmac_key_version'),
            outboxPending: Json::int($outbox, 'pending'),
            outboxFailed: Json::int($outbox, 'failed'),
            databaseConnection: Json::string($database, 'connection'),
            readWriteSplit: Json::bool($database, 'read_write_split'),
            databaseWriteOk: Json::bool(Json::object($database, 'write'), 'ok'),
            databaseReadOk: Json::bool(Json::object($database, 'read'), 'ok'),
            checkedAt: Json::string($data, 'checked_at'),
        );
    }
}
