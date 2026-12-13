<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Console\Commands\Finance\ReconcileWalletsCommand;
use App\DTOs\Finance\TransferDTO;
use App\Enums\Finance\ChainVerificationStatus;
use App\Enums\Finance\EntryType;
use App\Events\Finance\LedgerChainViolationDetected;
use App\Events\Finance\WalletDiscrepancyDetected;
use App\Models\LedgerEntry;
use App\Models\Wallet;
use App\Repositories\Contracts\WalletRepositoryInterface;
use App\Services\Finance\ReconcileWalletsService;
use App\Services\Finance\TransferFundsService;
use App\Services\Rust\RustLedgerBridge;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

final class LedgerHashChainTest extends TestCase
{
    use RefreshDatabase;

    private const string LIBRARY = 'rust/ledger_engine/target/release/libledger_engine.so';

    private function bridge(): RustLedgerBridge
    {
        return $this->app->make(RustLedgerBridge::class);
    }

    private function requireNativeLibrary(): void
    {
        if (! is_file(base_path(self::LIBRARY))) {
            $this->markTestSkipped('Biblioteca nativa ausente: rode `cargo build --release` em rust/ledger_engine.');
        }
    }

    private function fundedWallet(int $cents): Wallet
    {
        $wallet = Wallet::factory()->create();

        DB::transaction(fn () => $this->app->make(WalletRepositoryInterface::class)->appendLedgerEntry(
            $wallet, EntryType::CREDIT, $cents, (string) Str::uuid7(), (string) Str::uuid(), 'Depósito',
        ));

        return $wallet->refresh();
    }

    private function transfer(Wallet $from, Wallet $to, int $cents): void
    {
        $this->app->make(TransferFundsService::class)
            ->execute(new TransferDTO($from->user_id, $to->user_id, $cents, (string) Str::uuid(), 'x'));
    }

    /** Simula um atacante com acesso direto ao banco (revertido pelo RefreshDatabase). */
    private function disableImmutabilityTriggers(): void
    {
        $on = DB::getDriverName() === 'pgsql' ? ' ON ledger_entries' : '';
        DB::unprepared("DROP TRIGGER ledger_entries_prevent_update{$on}; DROP TRIGGER ledger_entries_prevent_delete{$on};");
    }

    /**
     * @return list<array{0: ChainVerificationStatus, 1: int|null}>
     */
    private function chainViolations(): array
    {
        return array_map(
            static fn ($v): array => [$v->status, $v->entryId],
            $this->app->make(ReconcileWalletsService::class)->execute(chunkSize: 2)->chainViolations,
        );
    }

    public function test_native_engine_is_loaded_when_library_is_built(): void
    {
        $this->requireNativeLibrary();

        $this->assertTrue($this->bridge()->isNative());
        $this->assertSame('rust-ffi', $this->bridge()->engine());
    }

    public function test_native_and_php_engines_produce_identical_hashes(): void
    {
        $this->requireNativeLibrary();
        $native = new RustLedgerBridge('k3y', base_path(self::LIBRARY));
        $php = new RustLedgerBridge('k3y', base_path(self::LIBRARY), preferNative: false);
        $this->assertTrue($native->isNative());
        $this->assertFalse($php->isNative());

        $previous = null;
        foreach ([[EntryType::CREDIT, 10_000, 10_000], [EntryType::DEBIT, 2_500, 7_500], [EntryType::DEBIT, 9_000, -1_500]] as [$type, $amount, $balance]) {
            $hash = $native->computeEntryHash(PHP_INT_MAX, $type, $amount, $balance, $previous);
            $this->assertSame($hash, $php->computeEntryHash(PHP_INT_MAX, $type, $amount, $balance, $previous));
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
            $previous = $hash;
        }
    }

    public function test_falls_back_to_php_when_library_is_unavailable(): void
    {
        $missing = new RustLedgerBridge('k3y', '/nao/existe/libledger_engine.so');

        $this->assertFalse($missing->isNative());
        $this->assertSame('php', $missing->engine());
        $this->assertSame(64, strlen($missing->computeEntryHash(1, EntryType::CREDIT, 1, 1, null)));
    }

    public function test_signing_requires_a_key_and_never_exposes_it(): void
    {
        $this->assertStringNotContainsString('super-secret', print_r(new RustLedgerBridge('super-secret', null), true));

        $this->expectException(LogicException::class);
        (new RustLedgerBridge('', null))->computeEntryHash(1, EntryType::CREDIT, 1, 1, null);
    }

    public function test_entries_are_chained_and_wallet_is_anchored_to_the_last_entry(): void
    {
        $a = $this->fundedWallet(10_000);
        $b = $this->fundedWallet(0);
        $this->transfer($a, $b, 2_500);
        $this->transfer($a, $b, 1_000);

        $entries = LedgerEntry::query()->where('wallet_id', $a->id)->orderBy('id')->get();
        $this->assertCount(3, $entries);

        $previous = null;
        foreach ($entries as $entry) {
            $expected = $this->bridge()->computeEntryHash($a->id, $entry->type, $entry->amount_cents, $entry->balance_after_cents, $previous);
            $this->assertSame($expected, $entry->entry_hash);
            $previous = $entry->entry_hash;
        }

        $this->assertSame($previous, $a->refresh()->last_entry_hash);
    }

    public function test_healthy_ledger_has_no_chain_violations_across_chunks(): void
    {
        Event::fake([LedgerChainViolationDetected::class, WalletDiscrepancyDetected::class]);
        $a = $this->fundedWallet(10_000);
        $b = $this->fundedWallet(1_000);
        foreach ([700, 300, 1_200, 50] as $cents) {
            $this->transfer($a, $b, $cents);
            $this->transfer($b, $a, intdiv($cents, 2));
        }

        $this->assertSame([], $this->chainViolations());
        Event::assertNotDispatched(LedgerChainViolationDetected::class);

        $this->artisan(ReconcileWalletsCommand::class, ['--sync' => true])
            ->expectsOutputToContain('Nenhuma divergência encontrada.')
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_detects_rewritten_amount_even_when_all_balances_are_consistent(): void
    {
        Event::fake([LedgerChainViolationDetected::class, WalletDiscrepancyDetected::class]);
        Log::spy();
        $wallet = $this->fundedWallet(10_000);
        $entry = LedgerEntry::query()->where('wallet_id', $wallet->id)->firstOrFail();

        // Atacante infla o depósito e ajusta saldo do lançamento e da carteira: a soma do ledger bate.
        $this->disableImmutabilityTriggers();
        DB::table('ledger_entries')->where('id', $entry->id)->update(['amount_cents' => 50_000, 'balance_after_cents' => 50_000]);
        DB::table('wallets')->where('id', $wallet->id)->update(['balance_cents' => 50_000]);

        $report = $this->app->make(ReconcileWalletsService::class)->execute();

        $this->assertSame(0, $report->discrepanciesCount, 'A reconciliação de saldo sozinha não detecta esta fraude.');
        $this->assertSame([[ChainVerificationStatus::HASH_MISMATCH, $entry->id]], array_map(
            static fn ($v): array => [$v->status, $v->entryId], $report->chainViolations,
        ));
        Event::assertDispatched(LedgerChainViolationDetected::class, fn (LedgerChainViolationDetected $e): bool => $e->violation->walletId === $wallet->id);
        Log::shouldHaveReceived('critical')->with('ledger_chain_violation_detected', \Mockery::on(
            fn (array $context): bool => $context['status'] === 'hash_mismatch' && $context['entry_id'] === $entry->id,
        ));

        $this->artisan(ReconcileWalletsCommand::class, ['--sync' => true])
            ->expectsOutputToContain('Cadeias de hash violadas: 1')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_detects_tampering_in_a_later_chunk_with_exact_entry(): void
    {
        Event::fake([LedgerChainViolationDetected::class, WalletDiscrepancyDetected::class]);
        $a = $this->fundedWallet(10_000);
        $b = $this->fundedWallet(0);
        foreach ([100, 200, 300, 400] as $cents) {
            $this->transfer($a, $b, $cents);
        }
        $target = LedgerEntry::query()->where('wallet_id', $a->id)->orderBy('id')->skip(3)->firstOrFail();

        $this->disableImmutabilityTriggers();
        DB::table('ledger_entries')->where('id', $target->id)->update(['description' => 'ok', 'entry_hash' => str_repeat('a', 64)]);

        $this->assertContains([ChainVerificationStatus::HASH_MISMATCH, $target->id], $this->chainViolations());
    }

    public function test_detects_deleted_entry_in_the_middle_of_the_chain(): void
    {
        Event::fake([LedgerChainViolationDetected::class, WalletDiscrepancyDetected::class]);
        $a = $this->fundedWallet(10_000);
        $b = $this->fundedWallet(0);
        $this->transfer($a, $b, 1_000);
        $this->transfer($a, $b, 2_000);
        $middle = LedgerEntry::query()->where('wallet_id', $a->id)->orderBy('id')->skip(1)->firstOrFail();

        $this->disableImmutabilityTriggers();
        DB::table('ledger_entries')->where('id', $middle->id)->delete();
        DB::table('wallets')->where('id', $a->id)->update(['balance_cents' => 8_000]); // soma volta a bater

        $violations = $this->chainViolations();
        $this->assertNotSame([], array_filter($violations, static fn (array $v): bool => $v[0] !== ChainVerificationStatus::VALID));
    }

    public function test_detects_removed_tail_through_wallet_anchor(): void
    {
        Event::fake([LedgerChainViolationDetected::class, WalletDiscrepancyDetected::class]);
        $a = $this->fundedWallet(10_000);
        $b = $this->fundedWallet(0);
        $this->transfer($a, $b, 1_000);
        $last = LedgerEntry::query()->where('wallet_id', $a->id)->orderByDesc('id')->firstOrFail();
        $this->assertNotNull($last->entry_hash);

        $this->disableImmutabilityTriggers();
        DB::table('ledger_entries')->where('id', $last->id)->delete();
        DB::table('wallets')->where('id', $a->id)->update(['balance_cents' => 10_000]);

        $remainingLastId = (int) LedgerEntry::query()->where('wallet_id', $a->id)->max('id');
        $this->assertContains([ChainVerificationStatus::ANCHOR_MISMATCH, $remainingLastId], $this->chainViolations());
    }

    public function test_detects_chain_forged_with_another_key(): void
    {
        Event::fake([LedgerChainViolationDetected::class, WalletDiscrepancyDetected::class]);
        $wallet = $this->fundedWallet(10_000);
        $entry = LedgerEntry::query()->where('wallet_id', $wallet->id)->firstOrFail();

        // Sem a chave real, o atacante só consegue assinar com outra chave: cadeia coerente, mas inválida.
        $forged = (new RustLedgerBridge('chave-do-atacante', null))
            ->computeEntryHash($wallet->id, EntryType::CREDIT, 99_000, 99_000, null);
        $this->disableImmutabilityTriggers();
        DB::table('ledger_entries')->where('id', $entry->id)->update(['amount_cents' => 99_000, 'balance_after_cents' => 99_000, 'entry_hash' => $forged]);
        DB::table('wallets')->where('id', $wallet->id)->update(['balance_cents' => 99_000, 'last_entry_hash' => $forged]);

        $this->assertSame([[ChainVerificationStatus::HASH_MISMATCH, $entry->id]], $this->chainViolations());
    }

    public function test_reports_entries_inserted_without_hash(): void
    {
        Event::fake([LedgerChainViolationDetected::class, WalletDiscrepancyDetected::class]);
        $wallet = $this->fundedWallet(10_000);

        $id = DB::table('ledger_entries')->insertGetId([
            'wallet_id' => $wallet->id,
            'reference_id' => (string) Str::uuid7(),
            'idempotency_key' => (string) Str::uuid(),
            'type' => 'credit',
            'amount_cents' => 500,
            'balance_after_cents' => 10_500,
            'description' => 'inserido por fora',
            'created_at' => now(),
        ]);
        DB::table('wallets')->where('id', $wallet->id)->update(['balance_cents' => 10_500]);

        $this->assertSame([[ChainVerificationStatus::MISSING_HASH, $id]], $this->chainViolations());
    }
}
