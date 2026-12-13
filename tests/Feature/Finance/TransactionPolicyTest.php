<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Events\User\UserRegistered;
use App\Listeners\Finance\CreateUserWalletListener;
use App\Models\AccountLimit;
use App\Models\User;
use App\Models\Wallet;
use App\Repositories\Contracts\WalletRepositoryInterface;
use App\Services\Finance\TransactionPolicyGuardService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithSignedApi;
use Tests\TestCase;

final class TransactionPolicyTest extends TestCase
{
    use InteractsWithSignedApi;
    use RefreshDatabase;

    private const string TZ = 'America/Sao_Paulo';

    private Wallet $sender;

    private Wallet $bob;

    private Wallet $carol;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at('2026-12-14 12:00');
        $this->sender = Wallet::factory()->create();
        $this->bob = Wallet::factory()->create();
        $this->carol = Wallet::factory()->create();

        $this->postSigned(route('api.v1.webhooks.deposits'), [
            'external_transaction_id' => 'psp-funding',
            'user_id' => $this->sender->user_id,
            'amount_cents' => 5_000_000,
            'currency' => 'BRL',
        ], signer: 'deposits')->assertCreated();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $localTime): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($localTime, self::TZ));
    }

    private function transfer(int $cents, ?Wallet $to = null, ?string $key = null): TestResponse
    {
        Sanctum::actingAs($this->sender->user()->firstOrFail());

        return $this->postSigned(
            route('api.v1.transfers.store'),
            ['to_user_id' => ($to ?? $this->bob)->user_id, 'amount_cents' => $cents, 'description' => 'policy'],
            $key === null ? [] : ['Idempotency-Key' => $key],
        );
    }

    private function withdraw(int $cents, string $destination = 'pix:eu@example.test'): TestResponse
    {
        Sanctum::actingAs($this->sender->user()->firstOrFail());

        return $this->postSigned(route('api.v1.withdrawals.store'), ['amount_cents' => $cents, 'destination' => $destination]);
    }

    /**
     * @param  array<string, int>  $limits
     */
    private function updateLimits(array $limits): TestResponse
    {
        Sanctum::actingAs($this->sender->user()->firstOrFail());
        $uri = route('api.v1.wallet.limits.update');
        $body = (string) json_encode($limits);

        return $this->putJson($uri, $limits, $this->signatureHeaders('PUT', $uri, $body));
    }

    private function senderBalance(): int
    {
        return $this->sender->refresh()->balance_cents;
    }

    public function test_registration_provisions_default_limits_with_the_wallet(): void
    {
        $id = $this->postJson(route('api.v1.users.store'), [
            'name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'Secr3t!pass', 'password_confirmation' => 'Secr3t!pass',
        ])->assertCreated()->json('data.id');

        $limit = AccountLimit::query()->where('user_id', $id)->sole();
        $this->assertSame([500_000, 100_000, 200_000, null, null], [
            $limit->daily_limit_cents, $limit->nightly_limit_cents, $limit->single_tx_limit_cents, $limit->pending_daily_limit_cents, $limit->effective_at,
        ]);
        $this->assertSame(1, Wallet::query()->where('user_id', $id)->count());

        // Reentrega do job não duplica nada.
        $this->app->make(CreateUserWalletListener::class)->handle(new UserRegistered(User::query()->findOrFail($id)));
        $this->assertSame(1, AccountLimit::query()->where('user_id', $id)->count());
    }

    public function test_single_transaction_limit_blocks_with_422(): void
    {
        $this->transfer(200_001)->assertUnprocessable()->assertExactJson(['message' => 'Valor acima do limite por transação.']);
        $this->withdraw(200_001)->assertUnprocessable()->assertExactJson(['message' => 'Valor acima do limite por transação.']);
        $this->transfer(200_000)->assertCreated();

        $this->assertSame(5_000_000 - 200_000, $this->senderBalance());
    }

    public function test_daily_limit_sums_the_debits_already_in_the_ledger_today(): void
    {
        $this->transfer(200_000)->assertCreated();
        $this->transfer(199_999)->assertCreated();
        $this->withdraw(99_000)->assertCreated(); // 498.999 debitados hoje

        $this->transfer(1_002)->assertUnprocessable()->assertExactJson(['message' => 'Valor acima do limite diário.']);
        $this->withdraw(1_002)->assertUnprocessable()->assertExactJson(['message' => 'Valor acima do limite diário.']);
        $this->transfer(1_001)->assertCreated(); // exatamente R$ 5.000,00
        $this->transfer(1)->assertUnprocessable();

        $this->assertSame(5_000_000 - 500_000, $this->senderBalance());

        // 23:59 ainda é o mesmo dia; 00:00 local zera a soma (é noite: vale o teto noturno de R$ 1.000).
        $this->at('2026-12-14 23:59');
        $this->transfer(1)->assertUnprocessable()->assertJsonPath('message', 'Valor acima do limite diário.');
        $this->at('2026-12-15 08:00');
        $this->transfer(200_000)->assertCreated();
    }

    public function test_nightly_limit_applies_between_20h_and_6h(): void
    {
        $this->at('2026-12-14 19:00');
        $this->transfer(150_000)->assertCreated(); // antes das 20h não conta para o teto noturno

        $this->at('2026-12-14 20:30');
        $this->transfer(100_001)->assertUnprocessable()->assertExactJson(['message' => 'Valor acima do limite noturno (20h às 6h).']);
        $this->transfer(60_000)->assertCreated();
        $this->withdraw(40_000)->assertCreated(); // R$ 1.000 na noite

        $this->at('2026-12-15 05:59'); // mesma noite, outro dia
        $this->transfer(1)->assertUnprocessable()->assertJsonPath('message', 'Valor acima do limite noturno (20h às 6h).');

        $this->at('2026-12-15 06:00');
        $this->transfer(150_000)->assertCreated();

        $local = static fn (string $time): CarbonImmutable => CarbonImmutable::parse($time, self::TZ);
        $this->assertEquals($local('2026-12-14 20:00'), TransactionPolicyGuardService::nightStartedAt($local('2026-12-15 05:59')));
        $this->assertEquals($local('2026-12-15 20:00'), TransactionPolicyGuardService::nightStartedAt($local('2026-12-15 20:00')));
        $this->assertNull(TransactionPolicyGuardService::nightStartedAt($local('2026-12-15 19:59')));
        $this->assertNull(TransactionPolicyGuardService::nightStartedAt($local('2026-12-15 06:00')));
    }

    public function test_limit_reduction_is_immediate_and_increase_waits_24_hours(): void
    {
        $this->updateLimits(['daily_limit_cents' => 100_000])->assertOk()
            ->assertJsonPath('data.daily_limit_cents', 100_000)
            ->assertJsonPath('data.pending.daily_limit_cents', null);
        $this->transfer(100_001)->assertUnprocessable()->assertJsonPath('message', 'Valor acima do limite diário.');

        $this->updateLimits(['daily_limit_cents' => 1_000_000, 'single_tx_limit_cents' => 300_000])->assertOk()
            ->assertJsonPath('data.daily_limit_cents', 100_000)
            ->assertJsonPath('data.single_tx_limit_cents', 200_000)
            ->assertJsonPath('data.pending.daily_limit_cents', 1_000_000)
            ->assertJsonPath('data.pending.single_tx_limit_cents', 300_000)
            ->assertJsonPath('data.pending.effective_at', CarbonImmutable::now()->addDay()->toIso8601String());
        $this->transfer(150_000)->assertUnprocessable()->assertJsonPath('message', 'Valor acima do limite diário.');

        $this->at('2026-12-15 11:59');
        $this->transfer(150_000)->assertUnprocessable();

        $this->at('2026-12-15 12:00'); // carência vencida
        $this->transfer(250_000)->assertCreated();

        // O próximo PUT consolida o pendente vencido; redução cancela o aumento pendente daquele limite.
        $this->updateLimits(['nightly_limit_cents' => 50_000])->assertOk()
            ->assertJsonPath('data.daily_limit_cents', 1_000_000)
            ->assertJsonPath('data.single_tx_limit_cents', 300_000)
            ->assertJsonPath('data.nightly_limit_cents', 50_000)
            ->assertJsonPath('data.pending.effective_at', null);
        $this->updateLimits(['daily_limit_cents' => 2_000_000])->assertOk()->assertJsonPath('data.pending.daily_limit_cents', 2_000_000);
        $this->updateLimits(['daily_limit_cents' => 400_000])->assertOk()
            ->assertJsonPath('data.daily_limit_cents', 400_000)
            ->assertJsonPath('data.pending.daily_limit_cents', null)
            ->assertJsonPath('data.pending.effective_at', null);

        $this->updateLimits([])->assertUnprocessable()->assertJsonValidationErrors('daily_limit_cents');
        $this->updateLimits(['nightly_limit_cents' => -1])->assertUnprocessable()->assertJsonValidationErrors('nightly_limit_cents');
        $this->updateLimits(['single_tx_limit_cents' => 100_000_001])->assertUnprocessable()->assertJsonValidationErrors('single_tx_limit_cents');
        $this->putJson(route('api.v1.wallet.limits.update'), ['daily_limit_cents' => 1])->assertUnauthorized(); // sem assinatura
        $this->assertSame(400_000, AccountLimit::query()->where('user_id', $this->sender->user_id)->value('daily_limit_cents'));
    }

    public function test_velocity_check_blocks_a_burst_of_identical_debits_with_429(): void
    {
        $first = (string) Str::uuid7();
        $this->transfer(1_000, key: $first)->assertCreated();
        $this->transfer(1_000)->assertCreated();
        $this->transfer(1_000)->assertCreated();

        $this->transfer(1_000)->assertTooManyRequests()
            ->assertHeader('Retry-After', '300')
            ->assertExactJson(['message' => 'Muitas operações idênticas em sequência. Tente novamente em alguns minutos.']);
        $this->transfer(1_000, key: $first)->assertOk(); // replay não é débito novo
        $this->transfer(1_001)->assertCreated(); // outro valor
        $this->transfer(1_000, $this->carol)->assertCreated(); // outro destino

        // Destino é o usuário: crédito em shards diferentes da mesma carteira conta junto.
        $repository = $this->app->make(WalletRepositoryInterface::class);
        $repository->createShard($this->carol, 1);
        $repository->createShard($this->carol, 2);
        $this->transfer(1_000, $this->carol)->assertCreated();
        $this->transfer(1_000, $this->carol)->assertCreated();
        $this->transfer(1_000, $this->carol)->assertTooManyRequests();

        $this->withdraw(500)->assertCreated();
        $this->withdraw(500)->assertCreated();
        $this->withdraw(500)->assertCreated();
        $this->withdraw(500)->assertTooManyRequests()->assertHeader('Retry-After', '300');
        $this->withdraw(500, 'pix:outro@example.test')->assertCreated();

        $this->assertSame(5_000_000 - 3_000 - 1_001 - 3_000 - 2_000, $this->senderBalance());

        // Fora da janela de 5 minutos a mesma operação volta a passar.
        $this->at('2026-12-14 12:05:01');
        $this->transfer(1_000)->assertCreated();
        $this->withdraw(500)->assertCreated();
    }
}
