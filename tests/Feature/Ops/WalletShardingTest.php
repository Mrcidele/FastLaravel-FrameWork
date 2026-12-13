<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use App\Console\Commands\Finance\ReconcileWalletsCommand;
use App\DTOs\Finance\TransferDTO;
use App\Enums\Finance\EntryType;
use App\Models\LedgerEntry;
use App\Models\Transfer;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Finance\ReconcileWalletsService;
use App\Services\Finance\TransferFundsService;
use App\Services\Rust\RustLedgerBridge;
use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithSignedApi;
use Tests\TestCase;

final class WalletShardingTest extends TestCase
{
    use InteractsWithSignedApi;
    use RefreshDatabase;

    private Wallet $hot;

    private Wallet $sender;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hot = Wallet::factory()->create();
        $this->sender = Wallet::factory()->create();
        $this->admin = User::factory()->create();
        $this->admin->forceFill(['is_admin' => true])->save();

        $this->deposit($this->sender, 1_000_000);
    }

    private function deposit(Wallet $wallet, int $cents): void
    {
        $this->postSigned(route('api.v1.webhooks.deposits'), [
            'external_transaction_id' => 'psp-'.Str::uuid7(),
            'user_id' => $wallet->user_id,
            'amount_cents' => $cents,
            'currency' => 'BRL',
        ], signer: 'deposits')->assertCreated();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function shard(int $walletId, array $body = [], ?User $as = null): TestResponse
    {
        Sanctum::actingAs($as ?? $this->admin);

        return $this->postJson(route('api.v1.ops.wallets.shard', ['walletId' => $walletId]), $body);
    }

    private function transfer(int $cents): void
    {
        $this->app->make(TransferFundsService::class)
            ->execute(new TransferDTO($this->sender->user_id, $this->hot->user_id, $cents, (string) Str::uuid7(), 'hot'));
    }

    /**
     * @return list<Wallet>
     */
    private function shards(): array
    {
        return array_values(Wallet::query()->where('parent_wallet_id', $this->hot->id)->orderBy('shard_index')->get()->all());
    }

    public function test_only_admins_can_shard_a_wallet(): void
    {
        $regular = $this->hot->user()->firstOrFail();
        $this->shard($this->hot->id, as: $regular)->assertForbidden()->assertJsonPath('message', 'Acesso restrito a administradores.');

        $this->app['auth']->forgetGuards();
        $this->postJson(route('api.v1.ops.wallets.shard', ['walletId' => $this->hot->id]))->assertUnauthorized();
        $this->assertSame(0, Wallet::query()->whereNotNull('parent_wallet_id')->count());

        // is_admin não é fillable: o cadastro não promove ninguém.
        $this->postJson(route('api.v1.users.store'), [
            'name' => 'Mallory', 'email' => 'mallory@example.test', 'password' => 'S3nha-forte!', 'password_confirmation' => 'S3nha-forte!', 'is_admin' => true,
        ])->assertCreated();
        $this->assertFalse(User::query()->where('email', 'mallory@example.test')->firstOrFail()->is_admin);
    }

    public function test_admin_creates_shards_idempotently(): void
    {
        $response = $this->shard($this->hot->id)->assertCreated()
            ->assertJsonPath('data.wallet_id', $this->hot->id)
            ->assertJsonPath('data.created_shards', 8)
            ->assertJsonCount(8, 'data.shards');
        $this->assertSame(range(1, 8), array_column($response->json('data.shards'), 'shard_index'));

        foreach ($this->shards() as $shard) {
            $this->assertSame([$this->hot->user_id, 'BRL', 0, null], [$shard->user_id, $shard->currency, $shard->balance_cents, $shard->last_entry_hash]);
        }

        $this->shard($this->hot->id)->assertOk()->assertJsonPath('data.created_shards', 0)->assertJsonCount(8, 'data.shards');
        $this->shard($this->hot->id, ['shards' => 4])->assertOk()->assertJsonCount(8, 'data.shards'); // nunca remove
        $this->shard($this->hot->id, ['shards' => 12])->assertCreated()->assertJsonPath('data.created_shards', 4)->assertJsonCount(12, 'data.shards');

        $this->shard($this->hot->id, ['shards' => 65])->assertUnprocessable()->assertJsonValidationErrors('shards');
        $this->shard($this->hot->id, ['shards' => 0])->assertUnprocessable()->assertJsonValidationErrors('shards');
        $this->shard($this->shards()[0]->id)->assertUnprocessable()->assertExactJson(['message' => 'Um shard não pode ser dividido em shards.']);
        $this->shard(999_999)->assertNotFound();

        // Shards não contam como carteira de topo: GET /wallet e POST /wallets seguem na principal.
        Sanctum::actingAs($this->hot->user()->firstOrFail());
        $this->postJson(route('api.v1.wallets.store'), ['currency' => 'BRL'])->assertOk();
        $this->assertSame(1, Wallet::query()->where('user_id', $this->hot->user_id)->whereNull('parent_wallet_id')->count());
    }

    public function test_credits_are_distributed_across_shards_and_balance_is_consolidated(): void
    {
        $this->shard($this->hot->id, ['shards' => 4])->assertCreated();

        for ($i = 1; $i <= 40; $i++) {
            $this->transfer($i * 100);
        }
        // Uma pela API completa (assinatura, Sanctum) e um depósito: também caem em shards.
        Sanctum::actingAs($this->sender->user()->firstOrFail());
        $this->postSigned(route('api.v1.transfers.store'), ['to_user_id' => $this->hot->user_id, 'amount_cents' => 500, 'description' => 'api'])->assertCreated();
        $this->deposit($this->hot, 7_000);

        $total = 100 * (40 * 41 / 2) + 500 + 7_000;
        $shards = $this->shards();
        $credited = array_filter($shards, static fn (Wallet $shard): bool => $shard->balance_cents > 0);

        $this->assertGreaterThanOrEqual(2, count($credited), 'os créditos foram sorteados entre os shards');
        $this->assertSame($total, array_sum(array_map(static fn (Wallet $shard): int => $shard->balance_cents, $shards)));
        $this->assertSame(0, $this->hot->refresh()->balance_cents, 'a principal não recebe créditos (nem trava) com shards');
        $this->assertSame(0, LedgerEntry::query()->where('wallet_id', $this->hot->id)->count());
        $shardIds = array_map(static fn (Wallet $shard): int => $shard->id, $shards);
        $this->assertSame(41, Transfer::query()->whereIn('to_wallet_id', $shardIds)->count());

        Sanctum::actingAs($this->hot->user()->firstOrFail());
        $this->getJson(route('api.v1.wallet.show'))->assertOk()->assertExactJson(['data' => ['balance_cents' => $total, 'currency' => 'BRL']]);
        $this->getJson(route('api.v1.wallet.entries'))->assertOk()->assertJsonCount(25, 'data')->assertJsonPath('data.0.amount_cents', 7_000);

        $this->shard($this->hot->id, ['shards' => 4])->assertOk()
            ->assertJsonPath('data.balance_cents', 0)
            ->assertJsonPath('data.consolidated_balance_cents', $total);
    }

    public function test_hmac_chain_and_reconciliation_stay_intact_on_every_shard(): void
    {
        $this->deposit($this->hot, 2_000); // lançamento na principal antes do sharding
        $this->shard($this->hot->id, ['shards' => 3])->assertCreated();
        for ($i = 1; $i <= 15; $i++) {
            $this->transfer(1_000 + $i);
        }

        $bridge = $this->app->make(RustLedgerBridge::class);
        foreach ([$this->hot, ...$this->shards()] as $wallet) {
            $wallet->refresh();
            $previous = null;
            foreach (LedgerEntry::query()->where('wallet_id', $wallet->id)->orderBy('id')->get() as $entry) {
                $this->assertSame($bridge->computeEntryHash(
                    $entry->key_version, $wallet->id, $entry->type, $entry->amount_cents, $entry->balance_after_cents, $entry->reference_id, $previous,
                ), $entry->entry_hash, "cadeia da carteira {$wallet->id} no lançamento {$entry->id}");
                $previous = $entry->entry_hash;
            }
            $this->assertSame($previous, $wallet->last_entry_hash, "âncora da carteira {$wallet->id}");
        }

        $report = $this->app->make(ReconcileWalletsService::class)->execute(chunkSize: 2);
        $this->assertTrue($report->isClean());
        $this->assertSame(5, $report->auditedCount, 'remetente, principal e 3 shards');
        $this->artisan(ReconcileWalletsCommand::class, ['--sync' => true])->assertExitCode(Command::SUCCESS);
    }

    public function test_refund_debits_the_shard_that_received_the_credit(): void
    {
        $this->shard($this->hot->id, ['shards' => 2])->assertCreated();
        Sanctum::actingAs($this->sender->user()->firstOrFail());
        $referenceId = $this->postSigned(route('api.v1.transfers.store'), [
            'to_user_id' => $this->hot->user_id, 'amount_cents' => 3_000, 'description' => 'x',
        ])->assertCreated()->json('data.reference_id');

        $shard = Wallet::query()->findOrFail(Transfer::query()->where('reference_id', $referenceId)->value('to_wallet_id'));
        $this->assertSame($this->hot->id, $shard->parent_wallet_id);
        $this->assertSame(3_000, $shard->balance_cents);

        $this->postSigned(route('api.v1.transfers.refund', ['referenceId' => $referenceId]))->assertCreated();

        $this->assertSame(0, $shard->refresh()->balance_cents);
        $this->assertSame(1_000_000, $this->sender->refresh()->balance_cents);
        $this->assertSame(EntryType::DEBIT, LedgerEntry::query()->where('wallet_id', $shard->id)->orderByDesc('id')->firstOrFail()->type);
        $this->assertTrue($this->app->make(ReconcileWalletsService::class)->execute()->isClean());
    }
}
