<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Enums\Finance\EntryType;
use App\Enums\Finance\WebhookEvent;
use App\Models\LedgerEntry;
use App\Models\OutboxWebhook;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Rust\RustLedgerBridge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithSignedApi;
use Tests\TestCase;

final class DepositAndWithdrawalTest extends TestCase
{
    use InteractsWithSignedApi;
    use RefreshDatabase;

    private Wallet $alice;

    private Wallet $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = Wallet::factory()->create();
        $this->bob = Wallet::factory()->create();
    }

    private function owner(Wallet $wallet): User
    {
        return $wallet->user()->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function deposit(array $overrides = [], string $signer = 'deposits'): TestResponse
    {
        return $this->postSigned(route('api.v1.webhooks.deposits'), [
            'external_transaction_id' => 'psp-tx-0001',
            'user_id' => $this->alice->user_id,
            'amount_cents' => 10_000,
            'currency' => 'BRL',
            ...$overrides,
        ], signer: $signer);
    }

    private function withdraw(int $amountCents, ?string $key = null, ?Wallet $as = null): TestResponse
    {
        Sanctum::actingAs($this->owner($as ?? $this->alice));

        return $this->postSigned(
            route('api.v1.withdrawals.store'),
            ['amount_cents' => $amountCents, 'destination' => 'pix:alice@example.test'],
            $key === null ? [] : ['Idempotency-Key' => $key],
        );
    }

    private function outboxCount(WebhookEvent $event): int
    {
        return OutboxWebhook::query()->where('event_type', $event)->count();
    }

    public function test_deposit_credits_the_wallet_and_enqueues_deposit_completed(): void
    {
        $response = $this->deposit()->assertCreated()
            ->assertJsonPath('data.external_transaction_id', 'psp-tx-0001')
            ->assertJsonPath('data.amount_cents', 10_000)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonMissingPath('data.balance_after_cents');

        $this->assertSame(10_000, $this->alice->refresh()->balance_cents);

        $entry = LedgerEntry::query()->sole();
        $this->assertSame(EntryType::CREDIT, $entry->type);
        $this->assertSame('deposit:psp-tx-0001', $entry->idempotency_key);
        $this->assertSame($response->json('data.reference_id'), $entry->reference_id);
        $this->assertNotNull($entry->entry_hash);

        $outbox = OutboxWebhook::query()->sole();
        $this->assertSame(WebhookEvent::DEPOSIT_COMPLETED, $outbox->event_type);
        $this->assertSame($entry->reference_id, $outbox->aggregate_id);
        $this->assertSame('psp-tx-0001', $outbox->payload['external_transaction_id']);
    }

    public function test_deposit_is_idempotent_by_external_transaction_id(): void
    {
        $first = $this->deposit()->assertCreated();
        // Reentrega do provedor (nova Idempotency-Key, mesmo external_transaction_id).
        $replay = $this->deposit()->assertOk();

        $this->assertSame($first->json('data.reference_id'), $replay->json('data.reference_id'));
        $this->assertSame(10_000, $this->alice->refresh()->balance_cents);
        $this->assertSame(1, LedgerEntry::query()->count());
        $this->assertSame(1, $this->outboxCount(WebhookEvent::DEPOSIT_COMPLETED));

        $this->deposit(['amount_cents' => 9_999])->assertConflict();
        $this->deposit(['user_id' => $this->bob->user_id])->assertConflict();
        $this->assertSame(10_000, $this->alice->refresh()->balance_cents);
    }

    public function test_deposit_requires_the_provider_signature(): void
    {
        // Assinado com o segredo dos clientes (API_SIGNING_SECRET): não pode criar dinheiro.
        $this->deposit(signer: 'api')->assertUnauthorized();
        $this->postJson(route('api.v1.webhooks.deposits'), ['external_transaction_id' => 'x'])->assertUnauthorized();

        config()->set('finance.deposit_webhook_secret', '');
        $this->deposit()->assertUnauthorized();

        $this->assertSame(0, LedgerEntry::query()->count());
        $this->assertSame(0, $this->alice->refresh()->balance_cents);
    }

    public function test_deposit_validation_and_wallet_errors(): void
    {
        $this->deposit(['amount_cents' => 0])->assertUnprocessable()->assertJsonValidationErrors('amount_cents');
        $this->deposit(['external_transaction_id' => str_repeat('a', 57)])->assertUnprocessable()->assertJsonValidationErrors('external_transaction_id');
        $this->deposit(['external_transaction_id' => 'tx with spaces'])->assertUnprocessable()->assertJsonValidationErrors('external_transaction_id');
        $this->deposit(['currency' => 'USD'])->assertUnprocessable();
        $this->deposit(['user_id' => User::factory()->create()->id])->assertUnprocessable(); // sem carteira

        $this->assertSame(0, LedgerEntry::query()->count());
    }

    public function test_withdrawal_with_enough_balance_debits_immediately(): void
    {
        $this->deposit()->assertCreated();

        $response = $this->withdraw(4_000)->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.amount_cents', 4_000)
            ->assertJsonPath('data.balance_after_cents', 6_000);

        $this->assertSame(6_000, $this->alice->refresh()->balance_cents);

        $outbox = OutboxWebhook::query()->where('event_type', WebhookEvent::WITHDRAWAL_REQUESTED)->sole();
        $this->assertSame($response->json('data.reference_id'), $outbox->aggregate_id);
        $this->assertSame('pix:alice@example.test', $outbox->payload['destination']);
        $this->assertSame(4_000, $outbox->payload['amount_cents']);
    }

    public function test_withdrawal_is_idempotent(): void
    {
        $this->deposit()->assertCreated();
        $key = (string) Str::uuid();

        $first = $this->withdraw(4_000, $key)->assertCreated();
        $replay = $this->withdraw(4_000, $key)->assertOk();

        $this->assertSame($first->json('data.reference_id'), $replay->json('data.reference_id'));
        $this->assertSame(6_000, $this->alice->refresh()->balance_cents);
        $this->assertSame(1, $this->outboxCount(WebhookEvent::WITHDRAWAL_REQUESTED));

        $this->withdraw(1_000, $key)->assertConflict();
        $this->withdraw(4_000, $key, as: $this->bob)->assertConflict();
    }

    public function test_withdrawal_without_enough_balance_is_rejected(): void
    {
        $this->deposit(['amount_cents' => 1_000])->assertCreated();

        $this->withdraw(1_001)->assertUnprocessable()->assertJsonPath('message', 'Saldo insuficiente para o saque.');

        $this->assertSame(1_000, $this->alice->refresh()->balance_cents);
        $this->assertSame(0, LedgerEntry::query()->where('type', EntryType::DEBIT)->count());
        $this->assertSame(0, $this->outboxCount(WebhookEvent::WITHDRAWAL_REQUESTED));

        // O valor exato do saldo passa; depois disso, nem 1 centavo.
        $this->withdraw(1_000)->assertCreated();
        $this->withdraw(1)->assertUnprocessable();
        $this->assertSame(0, $this->alice->refresh()->balance_cents);
    }

    public function test_withdrawal_requires_authentication_signature_and_valid_payload(): void
    {
        $this->postSigned(route('api.v1.withdrawals.store'), ['amount_cents' => 100, 'destination' => 'pix:x'])->assertUnauthorized();

        Sanctum::actingAs($this->owner($this->alice));
        $this->postJson(route('api.v1.withdrawals.store'), ['amount_cents' => 100, 'destination' => 'pix:x'], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnauthorized();
        $this->signedPostJson(route('api.v1.withdrawals.store'), ['amount_cents' => 100, 'destination' => 'pix:x'])
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->postSigned(route('api.v1.withdrawals.store'), ['amount_cents' => 0, 'destination' => str_repeat('x', 141)])
            ->assertUnprocessable()->assertJsonValidationErrors(['amount_cents', 'destination']);
    }

    public function test_withdrawals_have_their_own_rate_limit(): void
    {
        $this->deposit()->assertCreated();

        // Valores distintos: saques idênticos em rajada seriam barrados antes pelo velocity check.
        for ($i = 1; $i <= 20; $i++) {
            $this->withdraw($i)->assertCreated();
        }
        $this->withdraw(21)->assertTooManyRequests();

        // O contador de saques não consome o das transferências.
        $this->postSigned(route('api.v1.transfers.store'), [
            'to_user_id' => $this->bob->user_id,
            'amount_cents' => 1,
            'description' => 'Teste',
        ])->assertCreated();
    }

    public function test_hmac_chain_stays_valid_after_deposit_transfer_and_withdrawal(): void
    {
        $this->deposit()->assertCreated();

        Sanctum::actingAs($this->owner($this->alice));
        $this->postSigned(route('api.v1.transfers.store'), [
            'to_user_id' => $this->bob->user_id,
            'amount_cents' => 2_500,
            'description' => 'Aluguel',
        ])->assertCreated();

        $this->withdraw(3_000)->assertCreated();
        $this->withdraw(1_000, as: $this->bob)->assertCreated();

        $this->assertSame(4_500, $this->alice->refresh()->balance_cents);
        $this->assertSame(1_500, $this->bob->refresh()->balance_cents);

        // Cadeia encadeada por carteira: cada hash usa o anterior e a âncora aponta para o último.
        $bridge = $this->app->make(RustLedgerBridge::class);
        foreach ([$this->alice, $this->bob] as $wallet) {
            $entries = LedgerEntry::query()->where('wallet_id', $wallet->id)->orderBy('id')->get();
            $previous = null; // gênese
            foreach ($entries as $entry) {
                $expected = $bridge->computeEntryHash(
                    $entry->key_version, $wallet->id, $entry->type, $entry->amount_cents,
                    $entry->balance_after_cents, $entry->reference_id, $previous,
                );
                $this->assertSame($expected, $entry->entry_hash);
                $previous = $expected;
            }
            $this->assertNotNull($previous);
            $this->assertSame($previous, $wallet->refresh()->last_entry_hash);
        }

        $this->artisan('finance:reconcile-wallets', ['--sync' => true])
            ->expectsOutputToContain('Nenhuma divergência encontrada.')
            ->assertSuccessful();

        // Adulterar um lançamento (contornando as triggers via SQLite) quebra a verificação.
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER ledger_entries_prevent_update');
            DB::table('ledger_entries')->where('idempotency_key', 'deposit:psp-tx-0001')->update(['amount_cents' => 99_999]);
            $this->artisan('finance:reconcile-wallets', ['--sync' => true])->assertFailed();
        }
    }
}
