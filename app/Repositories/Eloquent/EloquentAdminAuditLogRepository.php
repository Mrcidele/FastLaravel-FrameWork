<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Ops\AdminAuditEntryDTO;
use App\Models\AdminAuditLog;
use App\Repositories\Contracts\AdminAuditLogRepositoryInterface;

final readonly class EloquentAdminAuditLogRepository implements AdminAuditLogRepositoryInterface
{
    public function __construct(
        private AdminAuditLog $model,
    ) {}

    public function record(AdminAuditEntryDTO $entry): void
    {
        $this->model->newQuery()->create([
            'actor_user_id' => $entry->actorUserId,
            'action' => $entry->action,
            'method' => $entry->method,
            'path' => $entry->path,
            'ip_address' => $entry->ipAddress,
            'trace_id' => $entry->traceId,
            'payload_hash' => $entry->payloadHash,
            'status_code' => $entry->statusCode,
        ]);
    }
}
