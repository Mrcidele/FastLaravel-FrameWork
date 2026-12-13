<?php

declare(strict_types=1);

namespace App\DTOs\Ops;

final readonly class AdminAuditEntryDTO
{
    public function __construct(
        public ?int $actorUserId,
        public string $action,
        public string $method,
        public string $path,
        public ?string $ipAddress,
        public ?string $traceId,
        /** sha256 hex do corpo bruto: registra o que foi enviado sem guardar o conteúdo. */
        public string $payloadHash,
        public int $statusCode,
    ) {}
}
