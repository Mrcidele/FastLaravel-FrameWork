<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\DTOs\Finance\RefundTransferDTO;
use App\DTOs\Finance\TransferDTO;
use App\Enums\Finance\OutboxStatus;
use App\Enums\Finance\WebhookEvent;
use App\Exceptions\Finance\InsufficientFundsException;
use App\Jobs\Finance\DispatchOutboxWebhookJob;
use App\Models\LedgerEntry;
use App\Models\OutboxWebhook;
use App\Models\Transfer;
use App\Models\Wallet;
use App\Repositories\Contracts\OutboxWebhookRepositoryInterface;
use App\Services\Finance\OutboxWebhookService;
use App\Services\Finance\RefundTransferService;
use App\Services\Finance\TransferFundsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

final class OutboxWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const string TARGET = 'https://hooks.example.test/finance';

    private const string SECRET = 'webhook-test-secret';

    private Wallet $sender;

    private Wallet $recipient;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('finance.webhooks.target_url', self::TARGET);
        config()->set('finance.webhooks.signing_secret', self::SECRET);
        CarbonImmutable::setTestNow('2026-12-13 10:00:00');

        $this->sender = Wallet::factory()->withBalance(10_000)->create();
        $this->recipient = Wallet::factory()->withBalance(500)->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function transfer(int $amountCents = 2_500): string
    {
        return $this->app->make(TransferFundsService::class)->execute(new TransferDTO(
            $this->sender->user_id, $this->recipient->user_id, $amountCents, (string) Str::uuid(), 'Aluguel',
        ))->referenceId;
    }

    private function outbox(): OutboxWebhook
    {
        return OutboxWebhook::query()->sole();
    }

    private function deliver(OutboxWebhook $webhook): OutboxWebhook
    {
        $this->app->make(OutboxWebhookService::class)->deliver($webhook->id);

        return $webhook->refresh();
    }

    public function test_transfer_writes_a_pending_outbox_message_with_its_payload(): void
    {
        $referenceId = $this->transfer();

        $webhook = $this->outbox();
        $this->assertSame(WebhookEvent::TRANSFER_COMPLETED, $webhook->event_type);
        $this->assertSame($referenceId, $webhook->aggregate_id);
        $this->assertSame(OutboxStatus::PENDING, $webhook->status);
        $this->assertSame(0, $webhook->attempts);
        $this->assertTrue(CarbonImmutable::now()->equalTo($webhook->next_retry_at));
        $this->assertSame([
            'reference_id' => $referenceId,
            'from_user_id' => $this->sender->user_id,
            'to_user_id' => $this->recipient->user_id,
            'amount_cents' => 2_500,
            'currency' => 'BRL',
            'status' => 'completed',
            'refund_reference_id' => null,
            'occurred_at' => CarbonImmutable::now()->toIso8601String(),
        ], $webhook->payload);
    }

    public function test_refund_writes_a_transfer_refunded_message(): void
    {
        $referenceId = $this->transfer();

        $result = $this->app->make(RefundTransferService::class)->execute(
            new RefundTransferDTO($referenceId, $this->sender->user_id, (string) Str::uuid()),
        );

        $refund = OutboxWebhook::query()->where('event_type', WebhookEvent::TRANSFER_REFUNDED)->sole();
        $this->assertSame($referenceId, $refund->aggregate_id);
        $this->assertSame('refunded', $refund->payload['status']);
        $this->assertSame($result->refundReferenceId, $refund->payload['refund_reference_id']);
        $this->assertSame(2, OutboxWebhook::query()->count());
    }

    public function test_outbox_write_happens_inside_the_transfer_transaction(): void
    {
        $baseline = DB::transactionLevel();
        $this->mock(OutboxWebhookRepositoryInterface::class, function (MockInterface $mock) use ($baseline): void {
            $mock->shouldReceive('enqueue')->once()->andReturnUsing(function () use ($baseline): never {
                $this->assertGreaterThan($baseline, DB::transactionLevel(), 'enqueue fora da transação');
                throw new RuntimeException('outbox indisponível');
            });
        });

        try {
            $this->transfer();
            $this->fail('A falha no outbox deveria abortar a transferência.');
        } catch (RuntimeException $e) {
            $this->assertSame('outbox indisponível', $e->getMessage());
        }

        $this->assertSame(0, LedgerEntry::query()->count());
        $this->assertSame(0, Transfer::query()->count());
        $this->assertSame(10_000, $this->sender->refresh()->balance_cents);
        $this->assertSame(500, $this->recipient->refresh()->balance_cents);
    }

    public function test_failed_transfer_does_not_write_to_the_outbox(): void
    {
        try {
            $this->transfer(amountCents: 10_001); // saldo de 10_000, dentro dos limites
        } catch (InsufficientFundsException) {
        }

        $this->assertSame(0, OutboxWebhook::query()->count());
    }

    public function test_delivery_sends_a_valid_hmac_signature_and_marks_as_delivered(): void
    {
        Http::fake([self::TARGET => Http::response(['ok' => true])]);
        $referenceId = $this->transfer();

        $this->artisan('finance:process-outbox')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($referenceId): bool {
            $timestamp = $request->header('X-Webhook-Timestamp')[0];
            $expected = hash_hmac('sha256', "{$timestamp}.{$request->body()}", self::SECRET);
            $body = json_decode($request->body(), true);

            return $request->url() === self::TARGET
                && $request->method() === 'POST'
                && $timestamp === (string) CarbonImmutable::now()->getTimestamp()
                && hash_equals($expected, $request->header('X-Webhook-Signature')[0])
                && is_array($body)
                && $body['id'] === $this->outbox()->id
                && $body['type'] === 'transfer.completed'
                && $body['data']['reference_id'] === $referenceId;
        });

        $webhook = $this->outbox();
        $this->assertSame(OutboxStatus::DELIVERED, $webhook->status);
        $this->assertSame(1, $webhook->attempts);
        $this->assertNotNull($webhook->delivered_at);
        $this->assertNull($webhook->next_retry_at);
    }

    public function test_signature_does_not_match_a_tampered_body(): void
    {
        Http::fake([self::TARGET => Http::response()]);
        $this->transfer();
        $this->artisan('finance:process-outbox')->assertSuccessful();

        Http::assertSent(function (Request $request): bool {
            $timestamp = $request->header('X-Webhook-Timestamp')[0];
            $tampered = str_replace('2500', '9999', $request->body());

            return $tampered !== $request->body()
                && ! hash_equals(hash_hmac('sha256', "{$timestamp}.{$tampered}", self::SECRET), $request->header('X-Webhook-Signature')[0]);
        });
    }

    public function test_server_error_schedules_exponential_retries_then_dead_letters(): void
    {
        Http::fake([self::TARGET => Http::response('boom', 500)]);
        $this->transfer();
        $webhook = $this->outbox();

        foreach ([1 => 60, 2 => 120, 3 => 240, 4 => 480] as $attempt => $delay) {
            $webhook = $this->deliver($webhook);

            $this->assertSame(OutboxStatus::PENDING, $webhook->status);
            $this->assertSame($attempt, $webhook->attempts);
            $this->assertSame('HTTP 500', $webhook->last_error);
            $this->assertTrue(CarbonImmutable::now()->addSeconds($delay)->equalTo($webhook->next_retry_at));
        }

        $webhook = $this->deliver($webhook);
        $this->assertSame(OutboxStatus::FAILED, $webhook->status);
        $this->assertSame(5, $webhook->attempts);
        $this->assertNull($webhook->next_retry_at);

        $this->deliver($webhook);
        Http::assertSentCount(5);
    }

    public function test_connection_timeout_counts_as_a_failed_attempt(): void
    {
        Http::fake([self::TARGET => Http::failedConnection('cURL error 28: Operation timed out')]);
        $this->transfer();

        $webhook = $this->deliver($this->outbox());

        $this->assertSame(OutboxStatus::PENDING, $webhook->status);
        $this->assertSame(1, $webhook->attempts);
        $this->assertStringContainsString('timed out', (string) $webhook->last_error);
    }

    public function test_process_outbox_only_dispatches_due_messages_and_reserves_them(): void
    {
        Queue::fake();
        Http::fake([self::TARGET => Http::response('boom', 500)]);
        $this->transfer();
        $this->deliver($this->outbox()); // próxima tentativa em 60s

        $this->artisan('finance:process-outbox')->assertSuccessful();
        Queue::assertNothingPushed();

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(60));
        $this->artisan('finance:process-outbox')->assertSuccessful();
        Queue::assertPushed(DispatchOutboxWebhookJob::class, fn (DispatchOutboxWebhookJob $job): bool => $job->outboxId === $this->outbox()->id);

        // Reservada: a execução seguinte não enfileira a mesma mensagem de novo.
        $this->artisan('finance:process-outbox')->assertSuccessful();
        Queue::assertPushed(DispatchOutboxWebhookJob::class, 1);
    }

    public function test_nothing_is_sent_without_target_or_secret(): void
    {
        Http::fake();
        config()->set('finance.webhooks.signing_secret', '');
        $this->transfer();

        $this->artisan('finance:process-outbox')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(OutboxStatus::PENDING, $this->outbox()->status);
        $this->assertSame(0, $this->outbox()->attempts);
    }
}
