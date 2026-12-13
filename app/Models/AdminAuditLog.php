<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Imutável: Eloquent lança LogicException em update/delete e o banco tem triggers BEFORE UPDATE/DELETE (e TRUNCATE no PostgreSQL).
 *
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['actor_user_id', 'action', 'method', 'path', 'ip_address', 'trace_id', 'payload_hash', 'status_code'])]
class AdminAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(static fn (): never => throw new LogicException('Admin audit logs are immutable.'));
        static::deleting(static fn (): never => throw new LogicException('Admin audit logs are immutable.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'actor_user_id' => 'int',
            'status_code' => 'int',
            'created_at' => 'immutable_datetime',
        ];
    }
}
