<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Ops\AdminAuditEntryDTO;

interface AdminAuditLogRepositoryInterface
{
    /** Só inserção: a tabela é imutável. */
    public function record(AdminAuditEntryDTO $entry): void;
}
