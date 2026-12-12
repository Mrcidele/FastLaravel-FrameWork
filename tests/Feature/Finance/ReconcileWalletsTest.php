<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Console\Commands\Finance\ReconcileWalletsCommand;
use App\DTOs\Finance\RefundTransferDTO;
use App\DTOs\Finance\TransferDTO;
use App\Enums\Finance\EntryType;
use App\Events\Finance\WalletDiscrepancyDetected;
use App\Jobs\Finance\ReconcileWalletsJob;
use App\Models\Wallet;
use App\Repositories\Contracts\WalletRepositoryInterface;
use App\Services\Finance\ReconcileWalletsService;
use App\Services\Finance\RefundTransferService;
use App\Services\Finance\TransferFundsService;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ReconcileWalletsTest extends TestCase
{
    use RefreshDatabase;

    /** Saldo inicial entra pelo ledger, como um depósito, para a carteira nascer íntegra. */
    private function fundedWallet(int $cents): Wallet
    {
        $wallet = Wallet::factory()->create();

        DB::transaction(fn () => $this->app->make(WalletRepositoryInterface::class)->appendLedgerEntry(
            $wallet, EntryType::CREDIT, $cents, (string) Str::uuid7(), (string) Str::uuid(), 'Depósito inicial',
        ));

        return $wallet->refresh();
    }

    /**
     * @return array{0: Wallet, 1: Wallet}
     */
    private function walletsWithHistory(): array
    {
        $a = $this->fundedWallet(10_000);
        $b = $this->fundedWallet(2_000);
        $transfers = $this->app->make(TransferFundsService::class);

        $transfers->execute(new TransferDTO($a->user_id, $b->user_id, 3_000, (string) Str::uuid(), 'x'));
        $transfers->execute(new TransferDTO($b->user_id, $a->user_id, 1_500, (string) Str::uuid(), 'y'));

        return [$a->refresh(), $b->refresh()];
    }

    public function test_healthy_wallets_have_no_discrepancies(): void
    {
        Event::fake([WalletDiscrepancyDetected::class]);
        [$a, $b] = $this->walletsWithHistory();
        Wallet::factory()->create(); // carteira sem lançamentos e saldo zero também é íntegra

        $report = $this->app->make(ReconcileWalletsService::class)->execute();

        $this->assertSame(3, $report->auditedCount);
        $this->assertSame(0, $report->discrepanciesCount);
        $this->assertSame([], $report->discrepancies);
        $this->assertSame([8_500, 3_500], [$a->balance_cents, $b->balance_cents]);
        Event::assertNotDispatched(WalletDiscrepancyDetected::class);

        $this->artisan(ReconcileWalletsCommand::class, ['--sync' => true])
            ->expectsOutputToContain('Nenhuma divergência encontrada.')
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_refunds_keep_ledger_and_balances_reconciled(): void
    {
        Event::fake([WalletDiscrepancyDetected::class]);
        $a = $this->fundedWallet(10_000);
        $b = $this->fundedWallet(0);

        $transfer = $this->app->make(TransferFundsService::class)
            ->execute(new TransferDTO($a->user_id, $b->user_id, 4_000, (string) Str::uuid(), 'x'));
        $this->app->make(RefundTransferService::class)
            ->execute(new RefundTransferDTO($transfer->referenceId, $a->user_id, (string) Str::uuid()));

        $this->assertSame([10_000, 0], [$a->refresh()->balance_cents, $b->refresh()->balance_cents]);
        $this->assertSame(0, $this->app->make(ReconcileWalletsService::class)->execute()->discrepanciesCount);
        Event::assertNotDispatched(WalletDiscrepancyDetected::class);
    }

    public function test_detects_direct_tampering_on_wallet_balance(): void
    {
        Event::fake([WalletDiscrepancyDetected::class]);
        Log::spy();
        [$a, $b] = $this->walletsWithHistory();

        DB::table('wallets')->where('id', $a->id)->update(['balance_cents' => 999_999]);

        $report = $this->app->make(ReconcileWalletsService::class)->execute();

        $this->assertSame(2, $report->auditedCount);
        $this->assertSame(1, $report->discrepanciesCount);
        $snapshot = $report->discrepancies[0];
        $this->assertSame([$a->id, 999_999, 8_500, 991_499], [
            $snapshot->walletId, $snapshot->storedBalanceCents, $snapshot->ledgerBalanceCents, $snapshot->differenceCents(),
        ]);

        Event::assertDispatchedTimes(WalletDiscrepancyDetected::class, 1);
        Event::assertDispatched(
            WalletDiscrepancyDetected::class,
            fn (WalletDiscrepancyDetected $e): bool => $e->snapshot->walletId === $a->id && $e->snapshot->userId === $a->user_id,
        );
        Log::shouldHaveReceived('critical')->once()->with('wallet_discrepancy_detected', [
            'wallet_id' => $a->id,
            'user_id' => $a->user_id,
            'stored_balance_cents' => 999_999,
            'ledger_balance_cents' => 8_500,
            'difference_cents' => 991_499,
        ]);

        $this->artisan(ReconcileWalletsCommand::class, ['--sync' => true])
            ->expectsOutputToContain('Divergências encontradas: 1')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_detects_wallet_with_balance_but_no_ledger_entries(): void
    {
        Event::fake([WalletDiscrepancyDetected::class]);
        Wallet::factory()->withBalance(1)->create();

        $this->artisan(ReconcileWalletsCommand::class, ['--sync' => true])->assertExitCode(Command::FAILURE);
        Event::assertDispatchedTimes(WalletDiscrepancyDetected::class, 1);
    }

    public function test_audits_every_wallet_across_chunks(): void
    {
        Event::fake([WalletDiscrepancyDetected::class]);
        $wallets = [];
        for ($i = 0; $i < 5; $i++) {
            $wallets[] = $this->fundedWallet(100 * ($i + 1));
        }
        DB::table('wallets')->whereIn('id', [$wallets[0]->id, $wallets[4]->id])->update(['balance_cents' => 0]);

        $report = $this->app->make(ReconcileWalletsService::class)->execute(chunkSize: 2);

        $this->assertSame(5, $report->auditedCount);
        $this->assertSame(
            [$wallets[0]->id, $wallets[4]->id],
            array_map(static fn ($s): int => $s->walletId, $report->discrepancies),
        );
    }

    public function test_command_queues_job_by_default(): void
    {
        Queue::fake();

        $this->artisan(ReconcileWalletsCommand::class)->assertExitCode(Command::SUCCESS);

        Queue::assertPushed(ReconcileWalletsJob::class, 1);
    }

    public function test_job_is_unique_and_delegates_to_service(): void
    {
        Event::fake([WalletDiscrepancyDetected::class]);
        Wallet::factory()->withBalance(1)->create();

        $this->assertInstanceOf(ShouldBeUnique::class, new ReconcileWalletsJob);

        ReconcileWalletsJob::dispatchSync();

        Event::assertDispatchedTimes(WalletDiscrepancyDetected::class, 1);
    }

    public function test_job_is_scheduled_daily_at_two_am_on_one_server(): void
    {
        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn ($event): bool => $event->description === ReconcileWalletsJob::class,
        ));

        $this->assertCount(1, $events);
        $this->assertSame('0 2 * * *', $events[0]->expression);
        $this->assertTrue($events[0]->withoutOverlapping);
        $this->assertTrue($events[0]->onOneServer);
    }
}
