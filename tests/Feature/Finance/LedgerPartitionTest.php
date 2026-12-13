<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Enums\Finance\EntryType;
use App\Models\LedgerEntry;
use App\Models\Wallet;
use App\Repositories\Contracts\LedgerPartitionRepositoryInterface;
use App\Repositories\Contracts\WalletRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

final class LedgerPartitionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function requirePostgres(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Particionamento declarativo só existe no PostgreSQL.');
        }
    }

    private function partitionOf(int $entryId): string
    {
        return (string) DB::scalar('SELECT tableoid::regclass::text FROM ledger_entries WHERE id = ?', [$entryId]);
    }

    private function insertRaw(Wallet $wallet, string $key, string $createdAt): void
    {
        DB::table('ledger_entries')->insert([
            'wallet_id' => $wallet->id,
            'reference_id' => (string) Str::uuid7(),
            'idempotency_key' => $key,
            'type' => EntryType::CREDIT->value,
            'amount_cents' => 1,
            'balance_after_cents' => 1,
            'description' => 'raw',
            'created_at' => $createdAt,
        ]);
    }

    public function test_command_is_a_no_op_without_a_partitioned_table(): void
    {
        $this->mock(LedgerPartitionRepositoryInterface::class, function (MockInterface $mock): void {
            $mock->shouldReceive('isPartitioned')->once()->andReturnFalse();
            $mock->shouldNotReceive('createMonthlyPartition');
        });

        $this->artisan('finance:ensure-ledger-partitions')
            ->expectsOutputToContain('nada a fazer')
            ->assertSuccessful();
    }

    public function test_only_postgres_reports_a_partitioned_ledger(): void
    {
        $repository = $this->app->make(LedgerPartitionRepositoryInterface::class);

        $this->assertSame(DB::getDriverName() === 'pgsql', $repository->isPartitioned());
    }

    public function test_migration_partitions_the_ledger_by_month(): void
    {
        $this->requirePostgres();

        $this->assertSame('p', DB::scalar("SELECT relkind::text FROM pg_class WHERE relname = 'ledger_entries'"));
        $this->assertSame('created_at', DB::scalar(
            "SELECT a.attname FROM pg_partitioned_table pt JOIN pg_class c ON c.oid = pt.partrelid
             JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = pt.partattrs[0] WHERE c.relname = 'ledger_entries'",
        ));

        $now = CarbonImmutable::now()->startOfMonth();
        foreach ([0, 1, 2] as $offset) {
            $name = 'ledger_entries_'.$now->addMonths($offset)->format('\yY\mm');
            $this->assertTrue((bool) DB::scalar('SELECT to_regclass(?) IS NOT NULL', [$name]), "{$name} ausente");
        }
    }

    public function test_command_creates_current_and_next_two_months_idempotently(): void
    {
        $this->requirePostgres();
        CarbonImmutable::setTestNow('2030-11-15 10:00:00');

        $this->artisan('finance:ensure-ledger-partitions')
            ->expectsTable(['partição', 'mês', 'status'], [
                ['ledger_entries_y2030m11', '2030-11', 'created'],
                ['ledger_entries_y2030m12', '2030-12', 'created'],
                ['ledger_entries_y2031m01', '2031-01', 'created'],
            ])
            ->assertSuccessful();

        $this->artisan('finance:ensure-ledger-partitions')
            ->expectsTable(['partição', 'mês', 'status'], [
                ['ledger_entries_y2030m11', '2030-11', 'existing'],
                ['ledger_entries_y2030m12', '2030-12', 'existing'],
                ['ledger_entries_y2031m01', '2031-01', 'existing'],
            ])
            ->assertSuccessful();

        $bounds = DB::scalar("SELECT pg_get_expr(relpartbound, oid) FROM pg_class WHERE relname = 'ledger_entries_y2030m12'");
        $this->assertSame("FOR VALUES FROM ('2030-12-01 00:00:00') TO ('2031-01-01 00:00:00')", $bounds);
    }

    public function test_entries_are_routed_to_their_month_and_stay_immutable(): void
    {
        $this->requirePostgres();
        CarbonImmutable::setTestNow('2030-11-15 10:00:00');
        $this->artisan('finance:ensure-ledger-partitions')->assertSuccessful();

        $wallet = Wallet::factory()->create();
        $repository = $this->app->make(WalletRepositoryInterface::class);
        $entry = DB::transaction(function () use ($repository, $wallet): LedgerEntry {
            $locked = $repository->findByUserIdForUpdate($wallet->user_id);
            $this->assertNotNull($locked);

            return $repository->appendLedgerEntry($locked, EntryType::CREDIT, 500, (string) Str::uuid7(), 'k-1', 'Depósito');
        });

        $this->assertSame('ledger_entries_y2030m11', $this->partitionOf($entry->id));
        $this->assertSame(500, $wallet->refresh()->balance_cents);

        foreach ([
            'UPDATE ledger_entries_y2030m11 SET amount_cents = 1',
            'DELETE FROM ledger_entries_y2030m11',
            'TRUNCATE ledger_entries_y2030m11',
            'TRUNCATE ledger_entries_default',
            'DELETE FROM ledger_entry_idempotency_keys',
        ] as $sql) {
            try {
                DB::transaction(fn () => DB::statement($sql));
                $this->fail("Deveria ter sido bloqueado: {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('immutable', $e->getMessage());
            }
        }
    }

    public function test_idempotency_key_stays_globally_unique_across_partitions(): void
    {
        $this->requirePostgres();
        CarbonImmutable::setTestNow('2030-11-15 10:00:00');
        $this->artisan('finance:ensure-ledger-partitions')->assertSuccessful();
        $wallet = Wallet::factory()->create();

        $this->insertRaw($wallet, 'same-key', '2030-11-20 00:00:00');

        $this->expectException(UniqueConstraintViolationException::class);
        DB::transaction(fn () => $this->insertRaw($wallet, 'same-key', '2030-12-20 00:00:00'));
    }

    public function test_month_already_in_the_default_partition_is_reported_as_blocked(): void
    {
        $this->requirePostgres();
        $wallet = Wallet::factory()->create();

        // Sem partição para 2035-03, o lançamento cai na default.
        $this->insertRaw($wallet, 'orphan', '2035-03-10 00:00:00');
        $this->assertSame('ledger_entries_default', (string) DB::scalar(
            "SELECT tableoid::regclass::text FROM ledger_entries WHERE idempotency_key = 'orphan'",
        ));

        CarbonImmutable::setTestNow('2035-03-01 03:00:00');
        $this->artisan('finance:ensure-ledger-partitions')
            ->expectsTable(['partição', 'mês', 'status'], [
                ['ledger_entries_y2035m03', '2035-03', 'blocked'],
                ['ledger_entries_y2035m04', '2035-04', 'created'],
                ['ledger_entries_y2035m05', '2035-05', 'created'],
            ])
            ->assertFailed();
    }
}
