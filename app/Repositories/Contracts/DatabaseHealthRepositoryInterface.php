<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Ops\DatabaseConnectionStatusDTO;

interface DatabaseHealthRepositoryInterface
{
    public function connectionName(): string;

    /**
     * Se a conexão padrão tem hosts de leitura próprios (DB_READ_HOST).
     */
    public function hasReadWriteSplit(): bool;

    /**
     * Executa SELECT 1 no PDO de escrita ou de leitura. Falha vira ok=false, sem a mensagem do driver.
     */
    public function probe(bool $write): DatabaseConnectionStatusDTO;
}
