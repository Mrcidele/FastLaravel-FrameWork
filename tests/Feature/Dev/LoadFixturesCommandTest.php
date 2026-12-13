<?php

declare(strict_types=1);

namespace Tests\Feature\Dev;

use App\Enums\Finance\EntryType;
use App\Models\LedgerEntry;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

final class LoadFixturesCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $output;

    protected function setUp(): void
    {
        parent::setUp();

        $this->output = sys_get_temp_dir().'/load-fixtures-'.bin2hex(random_bytes(6)).'.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->output);

        parent::tearDown();
    }

    public function test_creates_funded_accounts_with_tokens_in_a_private_file(): void
    {
        $this->artisan('dev:load-fixtures', ['--users' => 3, '--balance' => 7_000, '--output' => $this->output])
            ->assertSuccessful();

        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->output)), -4));
        /** @var list<array{user_id: int, token: string, email: string, phone: string}> $accounts */
        $accounts = json_decode((string) file_get_contents($this->output), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(3, $accounts);

        foreach ($accounts as $account) {
            $wallet = Wallet::query()->where('user_id', $account['user_id'])->sole();
            $this->assertSame(7_000, $wallet->balance_cents);
            $this->assertNotNull($wallet->last_entry_hash);

            // Saldo entrou como depósito no ledger, não por escrita direta na carteira.
            $credit = LedgerEntry::query()->where('wallet_id', $wallet->id)->sole();
            $this->assertSame(EntryType::CREDIT, $credit->type);
            $this->assertStringStartsWith('deposit:load-', (string) $credit->idempotency_key);

            $token = PersonalAccessToken::findToken($account['token']);
            $this->assertNotNull($token);
            $this->assertNotNull($token->expires_at);
            $this->assertMatchesRegularExpression('/^119\d{8}$/', $account['phone']);

            $this->withToken($account['token'])->getJson(route('api.v1.wallet.show'))
                ->assertOk()->assertJsonPath('data.balance_cents', 7_000);
            $this->app['auth']->forgetGuards();
        }

        $this->artisan('finance:reconcile-wallets', ['--sync' => true])->assertSuccessful();
    }

    public function test_rejects_invalid_options_and_production(): void
    {
        $this->artisan('dev:load-fixtures', ['--users' => 1, '--output' => $this->output])->assertExitCode(2);
        $this->artisan('dev:load-fixtures', ['--users' => 2])->assertExitCode(2);

        $this->app['env'] = 'production';
        $this->artisan('dev:load-fixtures', ['--output' => $this->output])->assertFailed();

        $this->assertFileDoesNotExist($this->output);
        $this->assertSame(0, Wallet::query()->count());
    }
}
