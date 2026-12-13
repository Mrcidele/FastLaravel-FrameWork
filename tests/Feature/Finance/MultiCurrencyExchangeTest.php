<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Console\Commands\Finance\ReconcileWalletsCommand;
use App\DTOs\Finance\TransferDTO;
use App\Enums\Finance\EntryType;
use App\Enums\Finance\WebhookEvent;
use App\Models\LedgerEntry;
use App\Models\OutboxWebhook;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Finance\ExchangeCurrencyService;
use App\Services\Finance\ReconcileWalletsService;
use App\Services\Finance\TransferFundsService;
use App\Services\Rust\RustLedgerBridge;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithSignedApi;
use Tests\TestCase;

final class MultiCurrencyExchangeTest extends TestCase
{
    use InteractsWithSignedApi;
    use RefreshDatabase;

    private User $user;

    private Wallet $brl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->brl = Wallet::factory()->create();
        $this->user = $this->brl->user()->firstOrFail();
    }

    private function deposit(int $cents, string $currency = 'BRL', ?User $user = null): void
    {
        $this->postSigned(route('api.v1.webhooks.deposits'), [
            'external_transaction_id' => 'psp-'.Str::uuid7(),
            'user_id' => ($user ?? $this->user)->id,
            'amount_cents' => $cents,
            'currency' => $currency,
        ], signer: 'deposits')->assertCreated();
    }

    private function openWallet(string $currency): TestResponse
    {
        Sanctum::actingAs($this->user);

        return $this->postJson(route('api.v1.wallets.store'), ['currency' => $currency]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function exchange(array $overrides = [], ?string $key = null): TestResponse
    {
        Sanctum::actingAs($this->user);

        return $this->postSigned(route('api.v1.wallets.exchange'), [
            'from_currency' => 'BRL',
            'to_currency' => 'USD',
            'amount_cents' => 10_000,
            'rate_micros' => 181_818,
            ...$overrides,
        ], $key === null ? [] : ['Idempotency-Key' => $key]);
    }

    private function wallet(string $currency): Wallet
    {
        return Wallet::query()->where('user_id', $this->user->id)->where('currency', $currency)->firstOrFail();
    }

    public function test_user_opens_additional_wallets_once_per_currency(): void
    {
        $this->openWallet(' usd ')->assertCreated()->assertExactJson(['data' => ['balance_cents' => 0, 'currency' => 'USD']]);
        $this->openWallet('USD')->assertOk()->assertExactJson(['data' => ['balance_cents' => 0, 'currency' => 'USD']]);
        $this->openWallet('EUR')->assertCreated()->assertJsonPath('data.currency', 'EUR');

        $this->openWallet('JPY')->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->openWallet('')->assertUnprocessable()->assertJsonValidationErrors('currency');

        $this->assertSame(['BRL', 'USD', 'EUR'], Wallet::query()->where('user_id', $this->user->id)->orderBy('id')->pluck('currency')->all());

        // A carteira principal (a do cadastro) continua sendo a de GET /wallet.
        $this->getJson(route('api.v1.wallet.show'))->assertOk()->assertJsonPath('data.currency', 'BRL');

        $this->app['auth']->forgetGuards();
        $this->postJson(route('api.v1.wallets.store'), ['currency' => 'USD'])->assertUnauthorized();
    }

    public function test_database_allows_one_wallet_per_user_and_currency(): void
    {
        Wallet::factory()->create(['user_id' => $this->user->id, 'currency' => 'USD']);

        $this->expectException(UniqueConstraintViolationException::class);
        Wallet::factory()->create(['user_id' => $this->user->id, 'currency' => 'USD']);
    }

    public function test_conversion_is_exact_integer_arithmetic(): void
    {
        $this->assertSame(1_818, ExchangeCurrencyService::convert(10_000, 181_818)); // 1818,18 → trunca
        $this->assertSame(67_059, ExchangeCurrencyService::convert(12_345, 5_432_100)); // 67059,2745
        // Em float, 100 × 0.29 = 28.999999999999996 e o floor daria 28.
        $this->assertSame(29, ExchangeCurrencyService::convert(100, 290_000));
        // O produto intermediário (1e20) estoura o int64; o bcmath não.
        $this->assertIsFloat(100_000_000 * 999_999_999_999);
        $this->assertSame(99_999_999_999_900, ExchangeCurrencyService::convert(100_000_000, 999_999_999_999));
        $this->assertSame(0, ExchangeCurrencyService::convert(1, 999_999));
    }

    public function test_exchange_brl_to_usd_debits_and_credits_exact_cents_with_one_reference(): void
    {
        $this->deposit(100_000);
        $this->openWallet('USD')->assertCreated();

        $response = $this->exchange()->assertCreated()
            ->assertJsonPath('data.from_currency', 'BRL')
            ->assertJsonPath('data.to_currency', 'USD')
            ->assertJsonPath('data.amount_cents', 10_000)
            ->assertJsonPath('data.converted_cents', 1_818)
            ->assertJsonPath('data.rate_micros', 181_818)
            ->assertJsonPath('data.from_balance_after_cents', 90_000)
            ->assertJsonPath('data.to_balance_after_cents', 1_818);

        $referenceId = $response->json('data.reference_id');
        $this->assertIsString($referenceId);
        $this->assertTrue(Str::isUuid($referenceId, 7));

        $this->assertSame(90_000, $this->wallet('BRL')->balance_cents);
        $this->assertSame(1_818, $this->wallet('USD')->balance_cents);

        $entries = LedgerEntry::query()->where('reference_id', $referenceId)->orderBy('id')->get();
        $this->assertCount(2, $entries);
        $this->assertSame([EntryType::DEBIT, EntryType::CREDIT], $entries->pluck('type')->all());
        $this->assertSame([$this->wallet('BRL')->id, $this->wallet('USD')->id], $entries->pluck('wallet_id')->all());
        $this->assertSame('Câmbio BRL→USD (taxa 0.181818)', $entries[0]->description);

        $outbox = OutboxWebhook::query()->where('event_type', WebhookEvent::WALLET_EXCHANGED)->sole();
        $this->assertSame($referenceId, $outbox->aggregate_id);
        $this->assertSame([
            'reference_id' => $referenceId,
            'user_id' => $this->user->id,
            'from_currency' => 'BRL',
            'to_currency' => 'USD',
            'amount_cents' => 10_000,
            'converted_cents' => 1_818,
            'rate_micros' => 181_818,
        ], array_diff_key($outbox->payload, ['occurred_at' => true]));
    }

    public function test_exchange_is_idempotent_and_conflicts_on_other_payload(): void
    {
        $this->deposit(100_000);
        $this->openWallet('USD');
        $key = (string) Str::uuid7();

        $first = $this->exchange(key: $key)->assertCreated()->json('data.reference_id');
        $this->exchange(key: $key)->assertOk()->assertJsonPath('data.reference_id', $first)->assertJsonPath('data.converted_cents', 1_818);
        $this->exchange(['amount_cents' => 5_000], $key)->assertConflict();
        $this->exchange(['rate_micros' => 200_000], $key)->assertConflict();

        $this->assertSame(90_000, $this->wallet('BRL')->balance_cents);
        $this->assertSame(1_818, $this->wallet('USD')->balance_cents);
        $this->assertSame(1, OutboxWebhook::query()->where('event_type', WebhookEvent::WALLET_EXCHANGED)->count());
    }

    public function test_exchange_to_the_same_currency_is_rejected_with_422(): void
    {
        $this->deposit(100_000);

        $this->exchange(['to_currency' => 'BRL'])->assertUnprocessable()->assertJsonValidationErrors('to_currency');
        $this->exchange(['from_currency' => 'brl', 'to_currency' => ' BRL'])->assertUnprocessable()->assertJsonValidationErrors('to_currency');

        $this->assertSame(1, LedgerEntry::query()->count(), 'só o depósito');
        $this->assertSame(100_000, $this->brl->refresh()->balance_cents);
    }

    public function test_exchange_rejects_invalid_requests_without_touching_the_ledger(): void
    {
        $this->deposit(1_000);

        $this->exchange()->assertUnprocessable()->assertExactJson(['message' => 'Carteira USD não encontrada.']);

        $this->openWallet('USD');
        $this->exchange(['amount_cents' => 1_001])->assertUnprocessable()->assertExactJson(['message' => 'Saldo insuficiente para o câmbio.']);
        $this->exchange(['amount_cents' => 1, 'rate_micros' => 999_999])->assertUnprocessable()
            ->assertExactJson(['message' => 'O valor convertido é menor que 1 centavo.']);
        $this->exchange(['to_currency' => 'JPY'])->assertUnprocessable()->assertJsonValidationErrors('to_currency');
        $this->exchange(['rate_micros' => 0])->assertUnprocessable()->assertJsonValidationErrors('rate_micros');
        $this->exchange(['rate_micros' => 1.5])->assertUnprocessable()->assertJsonValidationErrors('rate_micros');
        $this->exchange(['amount_cents' => 100_000_001])->assertUnprocessable()->assertJsonValidationErrors('amount_cents');

        Sanctum::actingAs($this->user);
        $body = ['from_currency' => 'BRL', 'to_currency' => 'USD', 'amount_cents' => 100, 'rate_micros' => 1_000_000];
        $this->signedPostJson(route('api.v1.wallets.exchange'), $body)->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->postJson(route('api.v1.wallets.exchange'), $body, ['Idempotency-Key' => (string) Str::uuid7()])->assertUnauthorized();

        $this->assertSame(1, LedgerEntry::query()->count(), 'só o depósito');
        $this->assertSame(1_000, $this->brl->refresh()->balance_cents);
    }

    public function test_exchanges_keep_the_hmac_chain_of_both_wallets_intact(): void
    {
        $this->deposit(100_000);
        $this->openWallet('USD');
        $this->deposit(500, 'USD'); // depósito em USD credita a carteira USD

        $this->exchange()->assertCreated();
        $this->exchange(['amount_cents' => 25_000, 'rate_micros' => 190_000])->assertCreated();
        $this->exchange(['from_currency' => 'USD', 'to_currency' => 'BRL', 'amount_cents' => 1_000, 'rate_micros' => 5_400_000])->assertCreated();

        $this->assertSame(100_000 - 10_000 - 25_000 + 5_400, $this->wallet('BRL')->balance_cents);
        $this->assertSame(500 + 1_818 + 4_750 - 1_000, $this->wallet('USD')->balance_cents);

        $bridge = $this->app->make(RustLedgerBridge::class);
        foreach (['BRL', 'USD'] as $currency) {
            $wallet = $this->wallet($currency);
            $previous = null;
            $entries = LedgerEntry::query()->where('wallet_id', $wallet->id)->orderBy('id')->get();
            $this->assertCount(4, $entries);
            foreach ($entries as $entry) {
                $this->assertSame($bridge->computeEntryHash(
                    $entry->key_version, $wallet->id, $entry->type, $entry->amount_cents, $entry->balance_after_cents, $entry->reference_id, $previous,
                ), $entry->entry_hash, "cadeia {$currency} no lançamento {$entry->id}");
                $previous = $entry->entry_hash;
            }
            $this->assertSame($previous, $wallet->last_entry_hash, "âncora da carteira {$currency}");
        }

        $report = $this->app->make(ReconcileWalletsService::class)->execute(chunkSize: 1);
        $this->assertTrue($report->isClean());
        $this->assertSame(2, $report->auditedCount);
        $this->artisan(ReconcileWalletsCommand::class, ['--sync' => true])->assertExitCode(Command::SUCCESS);
    }

    public function test_single_wallet_flows_keep_using_the_primary_wallet(): void
    {
        $this->deposit(10_000);
        $this->openWallet('USD');
        $this->deposit(3_000, 'USD');
        $recipient = Wallet::factory()->create();

        $this->app->make(TransferFundsService::class)
            ->execute(new TransferDTO($this->user->id, $recipient->user_id, 2_500, (string) Str::uuid(), 'x'));

        $this->assertSame(7_500, $this->wallet('BRL')->balance_cents);
        $this->assertSame(3_000, $this->wallet('USD')->balance_cents);
        $this->assertSame(2_500, $recipient->refresh()->balance_cents);

        // Depósito numa moeda sem carteira continua 422.
        $this->postSigned(route('api.v1.webhooks.deposits'), [
            'external_transaction_id' => 'psp-eur', 'user_id' => $this->user->id, 'amount_cents' => 1, 'currency' => 'EUR',
        ], signer: 'deposits')->assertUnprocessable();
    }
}
