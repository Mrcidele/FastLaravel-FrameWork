<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\DTOs\Finance\TransferDTO;
use App\Enums\Finance\EntryType;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Models\Wallet;
use App\Repositories\Contracts\WalletRepositoryInterface;
use App\Services\Finance\TransferFundsService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\Concerns\InteractsWithSignedApi;
use Tests\TestCase;

final class TransferFundsTest extends TestCase
{
    use InteractsWithSignedApi;
    use RefreshDatabase;

    private Wallet $sender;

    private Wallet $recipient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sender = Wallet::factory()->withBalance(10_000)->create();
        $this->recipient = Wallet::factory()->withBalance(500)->create();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'to_user_id' => $this->recipient->user_id,
            'amount_cents' => 2_500,
            'description' => '  Divisão do aluguel  ',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function transfer(array $payload, ?string $key, ?User $as = null): TestResponse
    {
        Sanctum::actingAs($as ?? $this->sender->user()->firstOrFail());

        return $this->signedPostJson(
            route('api.v1.transfers.store'),
            $payload,
            $key === null ? [] : ['Idempotency-Key' => $key],
        );
    }

    private function signedSum(string $referenceId): int
    {
        return LedgerEntry::query()->where('reference_id', $referenceId)->get()
            ->sum(fn (LedgerEntry $e): int => $e->type === EntryType::CREDIT ? $e->amount_cents : -$e->amount_cents);
    }

    public function test_valid_transfer_creates_balanced_double_entry(): void
    {
        $response = $this->transfer($this->payload(), (string) Str::uuid())
            ->assertCreated()
            ->assertJsonPath('data.amount_cents', 2_500)
            ->assertJsonPath('data.description', 'Divisão do aluguel')
            ->assertJsonPath('data.balance_after_cents', 7_500)
            ->assertJsonPath('data.to_user_id', $this->recipient->user_id);

        $referenceId = $response->json('data.reference_id');
        $this->assertIsString($referenceId);
        $this->assertTrue(Str::isUuid($referenceId));
        $this->assertSame('7', $referenceId[14], 'reference_id deve ser UUIDv7.');

        $entries = LedgerEntry::query()->where('reference_id', $referenceId)->get();
        $this->assertCount(2, $entries);
        $this->assertEqualsCanonicalizing(['debit', 'credit'], $entries->map(fn (LedgerEntry $e): string => $e->type->value)->all());
        $this->assertSame(0, $this->signedSum($referenceId));

        $this->assertSame(7_500, $this->sender->refresh()->balance_cents);
        $this->assertSame(3_000, $this->recipient->refresh()->balance_cents);

        $credit = $entries->firstOrFail(fn (LedgerEntry $e): bool => $e->type === EntryType::CREDIT);
        $this->assertSame(3_000, $credit->balance_after_cents);
    }

    public function test_response_never_exposes_recipient_balance(): void
    {
        $response = $this->transfer($this->payload(), (string) Str::uuid())->assertCreated();

        $data = $response->json('data');
        $this->assertIsArray($data);
        $this->assertSame(
            ['reference_id', 'from_user_id', 'to_user_id', 'amount_cents', 'description', 'balance_after_cents', 'created_at'],
            array_keys($data),
        );
        $this->assertSame(7_500, $data['balance_after_cents'], 'Saldo exposto é o do remetente.');
    }

    public function test_same_idempotency_key_does_not_debit_twice(): void
    {
        $key = (string) Str::uuid();

        $first = $this->transfer($this->payload(), $key)->assertCreated();
        $second = $this->transfer($this->payload(), $key)->assertOk();

        $this->assertSame($first->json('data.reference_id'), $second->json('data.reference_id'));
        $this->assertSame(7_500, $this->sender->refresh()->balance_cents);
        $this->assertSame(3_000, $this->recipient->refresh()->balance_cents);
        $this->assertDatabaseCount('ledger_entries', 2);
    }

    public function test_same_idempotency_key_with_different_payload_returns_conflict(): void
    {
        $key = (string) Str::uuid();
        $this->transfer($this->payload(), $key)->assertCreated();

        $this->transfer($this->payload(['amount_cents' => 9_000]), $key)->assertStatus(409);

        $this->assertSame(7_500, $this->sender->refresh()->balance_cents);
        $this->assertDatabaseCount('ledger_entries', 2);
    }

    public function test_idempotency_key_from_another_user_does_not_leak_their_transfer(): void
    {
        $key = (string) Str::uuid();
        $this->transfer($this->payload(), $key)->assertCreated();

        $attacker = Wallet::factory()->withBalance(10_000)->create();

        $this->transfer($this->payload(), $key, $attacker->user()->firstOrFail())
            ->assertStatus(409)
            ->assertJsonMissingPath('data');

        $this->assertSame(10_000, $attacker->refresh()->balance_cents);
    }

    public function test_insufficient_funds_returns_422_without_side_effects(): void
    {
        $this->transfer($this->payload(['amount_cents' => 10_001]), (string) Str::uuid())
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Saldo insuficiente para a transferência.']);

        $this->assertSame(10_000, $this->sender->refresh()->balance_cents);
        $this->assertSame(500, $this->recipient->refresh()->balance_cents);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_recipient_without_wallet_returns_422(): void
    {
        $userWithoutWallet = User::factory()->create();

        $this->transfer($this->payload(['to_user_id' => $userWithoutWallet->id]), (string) Str::uuid())
            ->assertUnprocessable();

        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_requires_authentication(): void
    {
        $this->signedPostJson(route('api.v1.transfers.store'), $this->payload(), ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnauthorized();
    }

    public function test_validates_header_and_payload(): void
    {
        $this->transfer($this->payload(), null)->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $this->transfer($this->payload(), 'not-a-uuid')->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);

        // Chave no corpo é ignorada: só o header vale.
        $this->transfer($this->payload(['idempotency_key' => (string) Str::uuid()]), null)
            ->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);

        $this->transfer([
            'to_user_id' => 999_999,
            'amount_cents' => 0,
            'description' => str_repeat('a', 256),
        ], (string) Str::uuid())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to_user_id', 'amount_cents', 'description']);

        $this->transfer($this->payload(['amount_cents' => 100_000_001]), (string) Str::uuid())
            ->assertUnprocessable()->assertJsonValidationErrors(['amount_cents']);

        $this->transfer($this->payload(['to_user_id' => $this->sender->user_id]), (string) Str::uuid())
            ->assertUnprocessable()->assertJsonValidationErrors(['to_user_id']);

        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_service_guards_reject_invalid_dto(): void
    {
        $service = $this->app->make(TransferFundsService::class);

        foreach ([
            new TransferDTO($this->sender->user_id, $this->recipient->user_id, 0, (string) Str::uuid(), 'x'),
            new TransferDTO($this->sender->user_id, $this->sender->user_id, 100, (string) Str::uuid(), 'x'),
        ] as $dto) {
            try {
                $service->execute($dto);
                $this->fail('InvalidArgumentException esperada.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_wallets_are_locked_in_ascending_order_regardless_of_argument_order(): void
    {
        $repository = $this->app->make(WalletRepositoryInterface::class);
        $low = min($this->sender->user_id, $this->recipient->user_id);
        $high = max($this->sender->user_id, $this->recipient->user_id);

        $this->assertSame([$low, $high], array_keys($repository->findTwoForUpdateOrdered($high, $low)));
        $this->assertSame([$low, $high], array_keys($repository->findTwoForUpdateOrdered($low, $high)));
    }

    public function test_ledger_entry_cannot_be_updated(): void
    {
        $this->transfer($this->payload(), (string) Str::uuid())->assertCreated();
        $entry = LedgerEntry::query()->firstOrFail();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Ledger entries are immutable.');

        $entry->description = 'adulterado';
        $entry->save();
    }

    public function test_ledger_entry_cannot_be_deleted(): void
    {
        $this->transfer($this->payload(), (string) Str::uuid())->assertCreated();
        $entry = LedgerEntry::query()->firstOrFail();

        try {
            $entry->delete();
            $this->fail('LogicException esperada.');
        } catch (LogicException $e) {
            $this->assertSame('Ledger entries are immutable.', $e->getMessage());
        }

        $this->assertDatabaseCount('ledger_entries', 2);
    }

    public function test_transfer_between_different_currencies_returns_422(): void
    {
        $usdWallet = Wallet::factory()->withBalance(1_000)->create(['currency' => 'USD']);

        $this->transfer($this->payload(['to_user_id' => $usdWallet->user_id]), (string) Str::uuid())
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'As carteiras de origem e destino usam moedas diferentes.']);

        $this->assertSame(10_000, $this->sender->refresh()->balance_cents);
        $this->assertSame(1_000, $usdWallet->refresh()->balance_cents);
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_database_rejects_raw_update_on_ledger_entries(): void
    {
        $this->transfer($this->payload(), (string) Str::uuid())->assertCreated();

        $this->assertDatabaseRejects(fn (): int => DB::table('ledger_entries')->update(['amount_cents' => 1]));

        $this->assertSame(0, DB::table('ledger_entries')->where('amount_cents', 1)->count());
    }

    public function test_database_rejects_raw_delete_on_ledger_entries(): void
    {
        $this->transfer($this->payload(), (string) Str::uuid())->assertCreated();

        $this->assertDatabaseRejects(fn (): int => DB::table('ledger_entries')->delete());

        $this->assertDatabaseCount('ledger_entries', 2);
    }

    /**
     * Executa dentro de savepoint para que o rollback mantenha a transação do teste válida (PostgreSQL).
     *
     * @param  callable(): int  $statement
     */
    private function assertDatabaseRejects(callable $statement): void
    {
        try {
            DB::transaction($statement);
            $this->fail('O banco deveria ter rejeitado a alteração.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Ledger entries are immutable.', $e->getMessage());
        }
    }
}
