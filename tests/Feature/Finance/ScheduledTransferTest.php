<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\DTOs\Finance\TransferDTO;
use App\Enums\Finance\ScheduledTransferStatus;
use App\Enums\Finance\TransferRecurrence;
use App\Models\LedgerEntry;
use App\Models\ScheduledTransfer;
use App\Models\Transfer;
use App\Models\Wallet;
use App\Repositories\Contracts\ScheduledTransferRepositoryInterface;
use App\Services\Finance\ProcessScheduledTransfersService;
use App\Services\Finance\TransferFundsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithSignedApi;
use Tests\TestCase;

final class ScheduledTransferTest extends TestCase
{
    use InteractsWithSignedApi;
    use RefreshDatabase;

    private Wallet $sender;

    private Wallet $recipient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at('2027-01-10 09:00:00');
        $this->sender = Wallet::factory()->create();
        $this->recipient = Wallet::factory()->create();

        $this->postSigned(route('api.v1.webhooks.deposits'), [
            'external_transaction_id' => 'psp-funding',
            'user_id' => $this->sender->user_id,
            'amount_cents' => 1_000_000,
            'currency' => 'BRL',
        ], signer: 'deposits')->assertCreated();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $utc): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($utc, 'UTC'));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function schedule(array $overrides = [], ?Wallet $as = null): TestResponse
    {
        Sanctum::actingAs(($as ?? $this->sender)->user()->firstOrFail());

        return $this->postSigned(route('api.v1.transfers.scheduled.store'), [
            'to_user_id' => $this->recipient->user_id,
            'amount_cents' => 10_000,
            'recurrence' => 'once',
            'next_run_at' => '2027-01-15T12:00:00Z',
            ...$overrides,
        ]);
    }

    private function cancel(string $id, Wallet $as): TestResponse
    {
        Sanctum::actingAs($as->user()->firstOrFail());
        $uri = route('api.v1.transfers.scheduled.destroy', ['scheduleId' => $id]);

        return $this->withHeaders($this->signatureHeaders('DELETE', $uri, '[]'))->deleteJson($uri);
    }

    private function process(): void
    {
        $this->artisan('finance:process-scheduled')->assertSuccessful();
    }

    private function balances(): array
    {
        return [$this->sender->refresh()->balance_cents, $this->recipient->refresh()->balance_cents];
    }

    public function test_creates_and_lists_own_schedules_with_cursor(): void
    {
        $this->schedule(['recurrence' => ' MONTHLY ', 'next_run_at' => '2027-01-15T09:30:00-03:00'])
            ->assertCreated()
            ->assertJsonPath('data.to_user_id', $this->recipient->user_id)
            ->assertJsonPath('data.amount_cents', 10_000)
            ->assertJsonPath('data.currency', 'BRL')
            ->assertJsonPath('data.recurrence', 'monthly')
            ->assertJsonPath('data.next_run_at', '2027-01-15T12:30:00+00:00')
            ->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.last_error', null);

        $this->schedule(['next_run_at' => '2027-01-10T08:59:00Z'])->assertUnprocessable()->assertJsonValidationErrors('next_run_at');
        $this->schedule(['recurrence' => 'daily'])->assertUnprocessable()->assertJsonValidationErrors('recurrence');
        $this->schedule(['to_user_id' => $this->sender->user_id])->assertUnprocessable()->assertJsonValidationErrors('to_user_id');
        $this->schedule(['amount_cents' => 0])->assertUnprocessable()->assertJsonValidationErrors('amount_cents');
        Sanctum::actingAs($this->sender->user()->firstOrFail());
        $this->postJson(route('api.v1.transfers.scheduled.store'), ['to_user_id' => $this->recipient->user_id])->assertUnauthorized();

        // Listagem: só os do próprio usuário, 25 por página, do mais novo para o mais antigo.
        $repository = $this->app->make(ScheduledTransferRepositoryInterface::class);
        foreach (range(1, 26) as $i) {
            $repository->create($this->sender->user_id, $this->sender->id, $this->recipient->id, $i, 'BRL', TransferRecurrence::WEEKLY, CarbonImmutable::now()->addDay());
        }
        $other = Wallet::factory()->create();
        $repository->create($other->user_id, $other->id, $this->recipient->id, 1, 'BRL', TransferRecurrence::ONCE, CarbonImmutable::now()->addDay());

        Sanctum::actingAs($this->sender->user()->firstOrFail());
        $page = $this->getJson(route('api.v1.transfers.scheduled.index'))->assertOk();
        $this->assertCount(25, $page->json('data'));
        $this->assertSame(26, $page->json('data.0.amount_cents'), 'mais novo primeiro');
        $cursor = $page->json('meta.next_cursor');
        $this->assertIsString($cursor);

        $last = $this->getJson(route('api.v1.transfers.scheduled.index', ['cursor' => $cursor]))->assertOk();
        $this->assertSame([1, 10_000], array_column($last->json('data'), 'amount_cents'));
        $this->assertNull($last->json('meta.next_cursor'));

        $forged = base64_encode((string) json_encode(['id' => 1, '_pointsToNextItems' => true]));
        $this->getJson(route('api.v1.transfers.scheduled.index', ['cursor' => $forged]))->assertUnprocessable();
    }

    public function test_only_the_owner_cancels_and_cancelled_schedules_never_run(): void
    {
        $id = $this->schedule()->assertCreated()->json('data.id');
        $intruder = Wallet::factory()->create();

        $this->cancel($id, $intruder)->assertForbidden();
        $this->assertSame(ScheduledTransferStatus::SCHEDULED, ScheduledTransfer::query()->findOrFail($id)->status);
        $this->cancel((string) Str::uuid7(), $this->sender)->assertNotFound();

        $this->cancel($id, $this->sender)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->cancel($id, $this->sender)->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->at('2027-01-15 12:01:00');
        $this->process();
        $this->assertSame([1_000_000, 0], $this->balances());
        $this->assertSame(0, Transfer::query()->count());

        // Concluído não volta a ser cancelado.
        $done = $this->schedule(['next_run_at' => '2027-01-15T12:05:00Z'])->assertCreated()->json('data.id');
        $this->at('2027-01-15 12:06:00');
        $this->process();
        $this->cancel($done, $this->sender)->assertStatus(409);
    }

    public function test_once_schedule_runs_a_single_transfer_and_completes(): void
    {
        $id = $this->schedule()->assertCreated()->json('data.id');
        $schedule = ScheduledTransfer::query()->findOrFail($id);
        $key = ProcessScheduledTransfersService::idempotencyKey($schedule);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $key, 'UUIDv5');
        $this->assertSame($key, ProcessScheduledTransfersService::idempotencyKey($schedule->refresh()), 'determinística');

        $this->at('2027-01-15 11:59:59');
        $this->process();
        $this->assertSame([1_000_000, 0], $this->balances(), 'ainda não venceu');

        $this->at('2027-01-15 12:00:00');
        $this->process();

        $this->assertSame([990_000, 10_000], $this->balances());
        $schedule->refresh();
        $this->assertSame(ScheduledTransferStatus::COMPLETED, $schedule->status);
        $this->assertNull($schedule->last_error);
        $debit = LedgerEntry::query()->where('idempotency_key', "{$key}:debit")->sole();
        $this->assertSame(ProcessScheduledTransfersService::DESCRIPTION, $debit->description);
        $this->assertSame(1, Transfer::query()->count());
    }

    public function test_monthly_recurrence_advances_next_run_at(): void
    {
        $id = $this->schedule(['recurrence' => 'monthly', 'next_run_at' => '2027-01-31T10:00:00Z'])->assertCreated()->json('data.id');

        $this->at('2027-01-31 10:00:30');
        $this->process();
        $schedule = ScheduledTransfer::query()->findOrFail($id);
        $this->assertSame(ScheduledTransferStatus::SCHEDULED, $schedule->status);
        $this->assertSame('2027-02-28 10:00:00', $schedule->next_run_at->toDateTimeString(), 'sem overflow para março');
        $this->assertSame([990_000, 10_000], $this->balances());

        $this->at('2027-02-28 10:00:00');
        $this->process();
        $this->assertSame('2027-03-28 10:00:00', $schedule->refresh()->next_run_at->toDateTimeString());
        $this->assertSame([980_000, 20_000], $this->balances());

        // Processador parado por meses: executa uma vez e pula para a próxima ocorrência futura.
        $this->at('2027-06-01 08:00:00');
        $this->process();
        $this->assertSame('2027-06-28 10:00:00', $schedule->refresh()->next_run_at->toDateTimeString());
        $this->assertSame([970_000, 30_000], $this->balances());

        $this->assertSame('2027-01-17 10:00:00', TransferRecurrence::WEEKLY->nextAfter(CarbonImmutable::parse('2027-01-10 10:00:00'))?->toDateTimeString());
        $this->assertNull(TransferRecurrence::ONCE->nextAfter(CarbonImmutable::now()));
    }

    public function test_running_the_command_twice_in_the_same_cycle_is_idempotent(): void
    {
        $id = $this->schedule(['recurrence' => 'weekly'])->assertCreated()->json('data.id');
        $this->at('2027-01-15 12:00:10');

        $this->process();
        $this->process();

        $this->assertSame([990_000, 10_000], $this->balances());
        $this->assertSame(1, Transfer::query()->count());
        $this->assertSame('2027-01-22 12:00:00', ScheduledTransfer::query()->findOrFail($id)->next_run_at->toDateTimeString());

        // Outro processador já executou esta ocorrência (mesma chave UUIDv5): o comando não debita de novo.
        $this->at('2027-01-22 12:00:00');
        $schedule = ScheduledTransfer::query()->findOrFail($id);
        $this->app->make(TransferFundsService::class)->execute(new TransferDTO(
            $this->sender->user_id, $this->recipient->user_id, 10_000, ProcessScheduledTransfersService::idempotencyKey($schedule), 'outro worker',
        ));
        $this->process();

        $this->assertSame([980_000, 20_000], $this->balances());
        $this->assertSame(2, Transfer::query()->count());
        $this->assertSame('2027-01-29 12:00:00', $schedule->refresh()->next_run_at->toDateTimeString());
    }

    public function test_business_refusals_consume_the_occurrence_and_are_recorded(): void
    {
        $once = $this->schedule(['amount_cents' => 2_000_000])->assertCreated()->json('data.id');
        $weekly = $this->schedule(['amount_cents' => 2_000_000, 'recurrence' => 'weekly'])->assertCreated()->json('data.id');

        $this->at('2027-01-15 12:00:00');
        $this->process();

        $this->assertSame([1_000_000, 0], $this->balances());
        $once = ScheduledTransfer::query()->findOrFail($once);
        $this->assertSame(ScheduledTransferStatus::CANCELLED, $once->status);
        $this->assertSame('Valor acima do limite por transação.', $once->last_error);
        $weekly = ScheduledTransfer::query()->findOrFail($weekly);
        $this->assertSame(ScheduledTransferStatus::SCHEDULED, $weekly->status);
        $this->assertSame('2027-01-22 12:00:00', $weekly->next_run_at->toDateTimeString());
        $this->assertSame('Valor acima do limite por transação.', $weekly->last_error);
    }
}
