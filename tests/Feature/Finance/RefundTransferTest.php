<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Enums\Finance\EntryType;
use App\Enums\Finance\PaymentStatus;
use App\Models\LedgerEntry;
use App\Models\Transfer;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithSignedApi;
use Tests\TestCase;

final class RefundTransferTest extends TestCase
{
    use InteractsWithSignedApi;
    use RefreshDatabase;

    private Wallet $sender;

    private Wallet $recipient;

    private string $referenceId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sender = Wallet::factory()->withBalance(10_000)->create();
        $this->recipient = Wallet::factory()->withBalance(500)->create();

        Sanctum::actingAs($this->owner($this->sender));
        $reference = $this->signedPostJson(route('api.v1.transfers.store'), [
            'to_user_id' => $this->recipient->user_id,
            'amount_cents' => 2_500,
            'description' => 'Pagamento',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.reference_id');

        $this->assertIsString($reference);
        $this->referenceId = $reference;
    }

    private function owner(Wallet $wallet): User
    {
        return $wallet->user()->firstOrFail();
    }

    private function refund(?string $key = null, ?User $as = null, ?string $referenceId = null): TestResponse
    {
        Sanctum::actingAs($as ?? $this->owner($this->sender));

        return $this->signedPostJson(
            route('api.v1.transfers.refund', ['referenceId' => $referenceId ?? $this->referenceId]),
            [],
            ['Idempotency-Key' => $key ?? (string) Str::uuid()],
        );
    }

    private function transfer(): Transfer
    {
        return Transfer::query()->where('reference_id', $this->referenceId)->firstOrFail();
    }

    public function test_transfer_is_persisted_as_completed(): void
    {
        $transfer = $this->transfer();

        $this->assertSame(PaymentStatus::COMPLETED, $transfer->status);
        $this->assertSame([$this->sender->id, $this->recipient->id, 2_500, 'BRL'], [
            $transfer->from_wallet_id, $transfer->to_wallet_id, $transfer->amount_cents, $transfer->currency,
        ]);
        $this->assertNull($transfer->refunded_at);
    }

    public function test_valid_refund_reverts_balances_and_marks_transfer_as_refunded(): void
    {
        $key = (string) Str::uuid();

        $response = $this->refund($key)
            ->assertCreated()
            ->assertJsonPath('data.reference_id', $this->referenceId)
            ->assertJsonPath('data.status', 'refunded')
            ->assertJsonPath('data.amount_cents', 2_500)
            ->assertJsonPath('data.balance_after_cents', 10_000);

        $this->assertSame(10_000, $this->sender->refresh()->balance_cents);
        $this->assertSame(500, $this->recipient->refresh()->balance_cents);

        $transfer = $this->transfer();
        $this->assertSame(PaymentStatus::REFUNDED, $transfer->status);
        $this->assertNotNull($transfer->refunded_at);

        $refundReference = $response->json('data.refund_reference_id');
        $this->assertIsString($refundReference);
        $this->assertNotSame($this->referenceId, $refundReference);
        $this->assertSame('7', $refundReference[14], 'refund_reference_id deve ser UUIDv7.');
        $this->assertSame($refundReference, $transfer->refund_reference_id);

        $entries = LedgerEntry::query()->where('reference_id', $refundReference)->get()->keyBy('idempotency_key');
        $this->assertCount(2, $entries);
        $debit = $entries->get("{$key}:refund_debit");
        $credit = $entries->get("{$key}:refund_credit");
        $this->assertNotNull($debit);
        $this->assertNotNull($credit);
        $this->assertSame([EntryType::DEBIT, $this->recipient->id], [$debit->type, $debit->wallet_id]);
        $this->assertSame([EntryType::CREDIT, $this->sender->id], [$credit->type, $credit->wallet_id]);

        $this->assertSame($debit->amount_cents, $credit->amount_cents, 'Partida dobrada: débito e crédito do estorno se anulam.');
        $this->assertSame(500, $debit->balance_after_cents);
        $this->assertSame(10_000, $credit->balance_after_cents);
    }

    public function test_second_refund_is_blocked_by_state_machine(): void
    {
        $this->refund()->assertCreated();

        $this->refund()
            ->assertStatus(409)
            ->assertExactJson(['message' => "Transferência com status 'refunded' não pode ser estornada."]);

        $this->assertSame(10_000, $this->sender->refresh()->balance_cents);
        $this->assertSame(500, $this->recipient->refresh()->balance_cents);
        $this->assertDatabaseCount('ledger_entries', 4);
    }

    public function test_same_idempotency_key_replays_refund_without_moving_money_twice(): void
    {
        $key = (string) Str::uuid();

        $first = $this->refund($key)->assertCreated();
        $second = $this->refund($key)->assertOk();

        $this->assertSame($first->json('data'), $second->json('data'));
        $this->assertSame(10_000, $this->sender->refresh()->balance_cents);
        $this->assertDatabaseCount('ledger_entries', 4);
    }

    public function test_refund_key_reused_for_another_transfer_returns_conflict(): void
    {
        $key = (string) Str::uuid();
        $this->refund($key)->assertCreated();

        Sanctum::actingAs($this->owner($this->sender));
        $other = $this->signedPostJson(route('api.v1.transfers.store'), [
            'to_user_id' => $this->recipient->user_id,
            'amount_cents' => 100,
            'description' => 'Outra',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.reference_id');
        $this->assertIsString($other);

        $this->refund($key, referenceId: $other)->assertStatus(409);

        $this->assertSame(PaymentStatus::COMPLETED, Transfer::query()->where('reference_id', $other)->firstOrFail()->status);
    }

    public function test_other_users_cannot_refund(): void
    {
        $outsider = Wallet::factory()->withBalance(50_000)->create();

        $this->refund(as: $this->owner($outsider))->assertForbidden();
        $this->refund(as: $this->owner($this->recipient))->assertForbidden();

        $this->assertSame(PaymentStatus::COMPLETED, $this->transfer()->status);
        $this->assertSame(7_500, $this->sender->refresh()->balance_cents);
        $this->assertDatabaseCount('ledger_entries', 2);
    }

    public function test_refund_is_blocked_when_recipient_already_spent_the_money(): void
    {
        $third = Wallet::factory()->create();
        Sanctum::actingAs($this->owner($this->recipient));
        $this->signedPostJson(route('api.v1.transfers.store'), [
            'to_user_id' => $third->user_id,
            'amount_cents' => 2_000,
            'description' => 'Gastou',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
        $this->assertSame(1_000, $this->recipient->refresh()->balance_cents);

        $this->refund()
            ->assertUnprocessable()
            ->assertExactJson(['message' => 'Saldo insuficiente na carteira de destino para o estorno.']);

        $this->assertSame(PaymentStatus::COMPLETED, $this->transfer()->status);
        $this->assertSame(7_500, $this->sender->refresh()->balance_cents);
        $this->assertSame(1_000, $this->recipient->refresh()->balance_cents);
    }

    public function test_unknown_or_malformed_reference_returns_404(): void
    {
        $this->refund(referenceId: (string) Str::uuid7())->assertNotFound();
        $this->refund(referenceId: 'not-a-uuid')->assertNotFound();
    }

    public function test_requires_authentication_and_idempotency_key(): void
    {
        $url = route('api.v1.transfers.refund', ['referenceId' => $this->referenceId]);
        $this->app['auth']->forgetGuards();

        $this->signedPostJson($url, [], ['Idempotency-Key' => (string) Str::uuid()])->assertUnauthorized();

        Sanctum::actingAs($this->owner($this->sender));
        $this->signedPostJson($url)->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $this->signedPostJson($url, [], ['Idempotency-Key' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);

        $this->assertSame(PaymentStatus::COMPLETED, $this->transfer()->status);
    }
}
