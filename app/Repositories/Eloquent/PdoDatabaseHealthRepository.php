<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Ops\DatabaseConnectionStatusDTO;
use App\Repositories\Contracts\DatabaseHealthRepositoryInterface;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\DatabaseManager;
use Throwable;

final readonly class PdoDatabaseHealthRepository implements DatabaseHealthRepositoryInterface
{
    public function __construct(
        private DatabaseManager $db,
        private Config $config,
    ) {}

    public function connectionName(): string
    {
        return $this->db->getDefaultConnection();
    }

    public function hasReadWriteSplit(): bool
    {
        return is_array($this->config->get('database.connections.'.$this->connectionName().'.read'));
    }

    public function probe(bool $write): DatabaseConnectionStatusDTO
    {
        $startedAt = hrtime(true);

        try {
            $connection = $this->db->connection();

            // Dentro de transação ou após escrita com "sticky", o PDO de leitura é o próprio primário.
            $pdo = $write ? $connection->getPdo() : $connection->getReadPdo();
            $pdo->query('SELECT 1');
        } catch (Throwable) {
            return DatabaseConnectionStatusDTO::down();
        }

        return new DatabaseConnectionStatusDTO(true, round((hrtime(true) - $startedAt) / 1e6, 2));
    }
}
