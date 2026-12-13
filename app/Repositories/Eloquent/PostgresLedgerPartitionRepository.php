<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Repositories\Contracts\LedgerPartitionRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\PostgresConnection;

final readonly class PostgresLedgerPartitionRepository implements LedgerPartitionRepositoryInterface
{
    private const string PARENT = 'ledger_entries';

    private const string DEFAULT_PARTITION = 'ledger_entries_default';

    public function __construct(
        private ConnectionResolverInterface $resolver,
    ) {}

    public function isPartitioned(): bool
    {
        $connection = $this->connection();
        if (! $connection instanceof PostgresConnection) {
            return false;
        }

        return (bool) $connection->scalar(
            'SELECT EXISTS (SELECT 1 FROM pg_partitioned_table pt JOIN pg_class c ON c.oid = pt.partrelid '
            .'WHERE c.relname = ? AND c.relnamespace = current_schema()::regnamespace)',
            [self::PARENT],
            useReadPdo: false,
        );
    }

    public function monthlyPartitionName(CarbonImmutable $month): string
    {
        return self::PARENT.'_'.$month->startOfMonth()->format('\yY\mm');
    }

    public function monthlyPartitionExists(CarbonImmutable $month): bool
    {
        return (bool) $this->connection()->scalar(
            'SELECT EXISTS (SELECT 1 FROM pg_inherits i JOIN pg_class child ON child.oid = i.inhrelid '
            .'JOIN pg_class parent ON parent.oid = i.inhparent '
            .'WHERE parent.relname = ? AND child.relname = ? AND parent.relnamespace = current_schema()::regnamespace)',
            [self::PARENT, $this->monthlyPartitionName($month)],
            useReadPdo: false,
        );
    }

    public function defaultPartitionHasRowsIn(CarbonImmutable $month): bool
    {
        [$from, $to] = self::bounds($month);

        return (bool) $this->connection()->scalar(
            'SELECT EXISTS (SELECT 1 FROM '.self::DEFAULT_PARTITION.' WHERE created_at >= ? AND created_at < ?)',
            [$from, $to],
            useReadPdo: false,
        );
    }

    public function createMonthlyPartition(CarbonImmutable $month): void
    {
        $connection = $this->connection();
        $name = $this->monthlyPartitionName($month);
        [$from, $to] = self::bounds($month);

        // CREATE ... PARTITION OF trava o pai: não fica esperando atrás de transações longas.
        $connection->statement("SET LOCAL lock_timeout = '5s'");
        // Nome e limites derivam só de datas formatadas (dígitos): seguros para DDL, que não aceita bindings.
        $connection->statement("CREATE TABLE IF NOT EXISTS {$name} PARTITION OF ".self::PARENT." FOR VALUES FROM ('{$from}') TO ('{$to}')");
        $connection->statement("CREATE OR REPLACE TRIGGER {$name}_prevent_truncate BEFORE TRUNCATE ON {$name} "
            .'FOR EACH STATEMENT EXECUTE FUNCTION ledger_entries_immutable()');
    }

    /**
     * @return array{string, string}
     */
    private static function bounds(CarbonImmutable $month): array
    {
        $start = $month->startOfMonth();

        return [$start->format('Y-m-d H:i:s'), $start->addMonth()->format('Y-m-d H:i:s')];
    }

    private function connection(): ConnectionInterface
    {
        return $this->resolver->connection();
    }
}
