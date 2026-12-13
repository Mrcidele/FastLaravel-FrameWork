<?php

declare(strict_types=1);

namespace Tests\Feature\Sdk;

use App\Models\Wallet;
use FastLaravel\LedgerSdk\Exceptions\AuthenticationException;
use FastLaravel\LedgerSdk\Exceptions\ConflictException;
use FastLaravel\LedgerSdk\Exceptions\LedgerEdgeException;
use FastLaravel\LedgerSdk\Exceptions\RateLimitException;
use FastLaravel\LedgerSdk\Exceptions\ServiceUnavailableException;
use FastLaravel\LedgerSdk\Exceptions\TransportException;
use FastLaravel\LedgerSdk\Exceptions\UnexpectedResponseException;
use FastLaravel\LedgerSdk\Exceptions\ValidationException;
use FastLaravel\LedgerSdk\LedgerEdgeClient;
use FastLaravel\LedgerSdk\Models\EntryType;
use FastLaravel\LedgerSdk\Models\ExchangeInput;
use FastLaravel\LedgerSdk\Models\LimitsInput;
use FastLaravel\LedgerSdk\Models\ScheduledTransferInput;
use FastLaravel\LedgerSdk\Models\TransferInput;
use FastLaravel\LedgerSdk\Models\WithdrawalInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Tests\TestCase;

/**
 * O SDK fala com a aplicação de verdade: o fake do Http Client repassa cada requisição ao kernel do Laravel
 * (rotas, VerifyPayloadSignatureMiddleware, Sanctum, throttle, banco).
 */
final class LedgerEdgeClientTest extends TestCase
{
    use RefreshDatabase;

    private Wallet $sender;

    private Wallet $recipient;

    /** @var list<ClientRequest> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->sender = Wallet::factory()->withBalance(10_000)->create();
        $this->recipient = Wallet::factory()->withBalance(0)->create();
        $this->recipient->user()->firstOrFail()->forceFill(['email' => 'bia@example.test', 'phone' => '11988887777'])->save();
    }

    private function client(?Wallet $as = null, ?string $secret = null): LedgerEdgeClient
    {
        $user = ($as ?? $this->sender)->user()->firstOrFail();
        $factory = new Factory;
        $factory->fake(function (ClientRequest $request) {
            $this->sent[] = $request;
            $this->app['auth']->forgetGuards();

            $server = ['CONTENT_TYPE' => $request->header('Content-Type')[0] ?? 'application/json'];
            foreach ($request->headers() as $name => $values) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = implode(', ', $values);
            }
            $response = $this->call($request->method(), $request->url(), server: $server, content: $request->body());

            return Factory::response((string) $response->getContent(), $response->getStatusCode(), $response->headers->all());
        });

        return new LedgerEdgeClient(
            $factory,
            'http://localhost',
            $user->createToken('sdk')->plainTextToken,
            $secret ?? (string) config('finance.api_signing_secret'),
        );
    }

    /**
     * @param  array<string, mixed>|string  $body
     * @param  array<string, string>  $headers
     */
    private function stubbed(array|string $body, int $status, array $headers = []): LedgerEdgeClient
    {
        $factory = new Factory;
        $factory->fake(['*' => Factory::response($body, $status, $headers)]);

        return new LedgerEdgeClient($factory, 'http://localhost', 'token', 'secret');
    }

    public function test_reads_and_signed_writes_through_the_real_api(): void
    {
        $client = $this->client();

        $wallet = $client->getWallet();
        $this->assertSame(10_000, $wallet->balanceCents);
        $this->assertSame('BRL', $wallet->currency);

        $traceparent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
        $first = $client->transfer(TransferInput::toUser($this->recipient->user_id, 2_500, 'Aluguel'), traceparent: $traceparent);
        $this->assertFalse($first->replayed);
        $this->assertSame(7_500, $first->data->balanceAfterCents);
        $this->assertSame($this->recipient->user_id, $first->data->toUserId);
        $this->assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $first->traceId, 'traceparent propagado até o Laravel');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $first->idempotencyKey);

        $replay = $client->transfer(TransferInput::toUser($this->recipient->user_id, 2_500, 'Aluguel'), $first->idempotencyKey);
        $this->assertTrue($replay->replayed);
        $this->assertSame($first->data->referenceId, $replay->data->referenceId);

        $byKey = $client->transfer(TransferInput::toKey('(11) 98888-7777', 500, 'Café'));
        $this->assertSame('11988887777', $byKey->data->toKey);
        $this->assertNull($byKey->data->toUserId, 'id interno do destinatário não sai na transferência por chave');

        $page = $client->listEntries(EntryType::DEBIT);
        $this->assertCount(2, $page->entries);
        $this->assertSame(EntryType::DEBIT, $page->entries[0]->type);
        $this->assertSame(25, $page->perPage);
        $this->assertNull($page->nextCursor);

        $refund = $client->refundTransfer($byKey->data->referenceId);
        $this->assertSame('refunded', $refund->data->status);
        $this->assertSame(7_500, $refund->data->balanceAfterCents);

        $withdrawal = $client->requestWithdrawal(new WithdrawalInput(1_000, 'pix:bia@example.test'));
        $this->assertSame('pending', $withdrawal->data->status);
        $this->assertSame(6_500, $withdrawal->data->balanceAfterCents);

        $health = $client->getOpsHealth();
        $this->assertFalse($health->isDegraded());
        $this->assertSame(4, $health->outboxPending, '2 transferências, 1 estorno e 1 saque no outbox');
        $this->assertSame($traceparent, $this->sent[1]->header('traceparent')[0], 'traceparent informado é repassado');

        // GET sai sem assinatura nem Idempotency-Key; toda escrita sai assinada e com traceparent.
        foreach ($this->sent as $request) {
            $this->assertMatchesRegularExpression('/^00-[0-9a-f]{32}-[0-9a-f]{16}-01$/', $request->header('traceparent')[0]);
            $this->assertSame($request->method() === 'POST', $request->hasHeader('X-Signature'));
            $this->assertSame($request->method() === 'POST', $request->hasHeader('Idempotency-Key'));
        }
    }

    public function test_multi_currency_wallet_and_exchange_through_the_real_api(): void
    {
        $client = $this->client();

        $usd = $client->createWallet('USD');
        $this->assertFalse($usd->replayed);
        $this->assertSame(['balanceCents' => 0, 'currency' => 'USD'], (array) $usd->data);
        $this->assertTrue($client->createWallet('USD')->replayed, 'moeda já aberta volta com 200');

        $exchange = $client->exchangeCurrency(new ExchangeInput('BRL', 'USD', 2_000, 181_818));
        $this->assertFalse($exchange->replayed);
        $this->assertSame(363, $exchange->data->convertedCents);
        $this->assertSame(8_000, $exchange->data->fromBalanceAfterCents);
        $this->assertSame(363, $exchange->data->toBalanceAfterCents);
        $this->assertSame('{"from_currency":"BRL","to_currency":"USD","amount_cents":2000,"rate_micros":181818}', end($this->sent)->body());

        $replay = $client->exchangeCurrency(new ExchangeInput('BRL', 'USD', 2_000, 181_818), $exchange->idempotencyKey);
        $this->assertTrue($replay->replayed);
        $this->assertSame($exchange->data->referenceId, $replay->data->referenceId);

        $e = $this->catch(fn () => $client->exchangeCurrency(new ExchangeInput('BRL', 'BRL', 1, 1_000_000)));
        $this->assertInstanceOf(ValidationException::class, $e);
        $this->assertSame(['to_currency'], array_keys($e->errors));
    }

    public function test_admin_shards_a_wallet_through_the_real_api(): void
    {
        $e = $this->catch(fn () => $this->client()->shardWallet($this->recipient->id, 2));
        $this->assertSame(LedgerEdgeException::class, $e::class);
        $this->assertSame(403, $e->status);

        $this->sender->user()->firstOrFail()->forceFill(['is_admin' => true])->save();
        $result = $this->client()->shardWallet($this->recipient->id, 2);
        $this->assertFalse($result->replayed);
        $this->assertSame(2, $result->data->createdShards);
        $this->assertSame([1, 2], array_map(static fn ($shard): int => $shard->shardIndex, $result->data->shards));
        $this->assertTrue($this->client()->shardWallet($this->recipient->id, 2)->replayed, 'nada a criar → 200');

        $this->client()->transfer(TransferInput::toUser($this->recipient->user_id, 700, 'x'));
        $this->assertSame(700, $this->client($this->recipient)->getWallet()->balanceCents, 'saldo consolidado com os shards');
    }

    public function test_update_limits_through_the_real_api(): void
    {
        $limits = $this->client()->updateLimits(new LimitsInput(dailyLimitCents: 300_000, singleTxLimitCents: 900_000));

        $this->assertSame(300_000, $limits->dailyLimitCents, 'redução vale na hora');
        $this->assertSame(200_000, $limits->singleTxLimitCents);
        $this->assertSame(900_000, $limits->pendingSingleTxLimitCents, 'aumento fica pendente');
        $this->assertNotNull($limits->effectiveAt);
        $this->assertNull($limits->pendingDailyLimitCents);

        $request = end($this->sent);
        $this->assertSame('PUT', $request->method());
        $this->assertSame('{"daily_limit_cents":300000,"single_tx_limit_cents":900000}', $request->body());
        $this->assertTrue($request->hasHeader('X-Signature'));
    }

    public function test_scheduled_transfers_through_the_real_api(): void
    {
        $client = $this->client();
        $runAt = new \DateTimeImmutable('+1 day', new \DateTimeZone('America/Sao_Paulo'));

        $schedule = $client->scheduleTransfer(new ScheduledTransferInput($this->recipient->user_id, 1_500, 'monthly', $runAt));
        $this->assertSame('scheduled', $schedule->status);
        $this->assertSame($this->recipient->user_id, $schedule->toUserId);
        $this->assertSame(
            '{"to_user_id":'.$this->recipient->user_id.',"amount_cents":1500,"recurrence":"monthly","next_run_at":"'
            .$runAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z').'"}',
            end($this->sent)->body(),
        );

        $page = $client->listScheduledTransfers();
        $this->assertSame([$schedule->id], array_map(static fn ($s): string => $s->id, $page->schedules));
        $this->assertNull($page->nextCursor);

        $e = $this->catch(fn () => $this->client($this->recipient)->cancelScheduledTransfer($schedule->id));
        $this->assertSame(LedgerEdgeException::class, $e::class);
        $this->assertSame(403, $e->status);

        $cancelled = $client->cancelScheduledTransfer($schedule->id);
        $this->assertSame('cancelled', $cancelled->status);
        $request = end($this->sent);
        $this->assertSame(['DELETE', '{}'], [$request->method(), $request->body()]);
        $this->assertTrue($request->hasHeader('X-Signature'));
    }

    public function test_typed_errors_from_the_real_api(): void
    {
        $client = $this->client();

        $e = $this->catch(fn () => $this->client(secret: 'outro-segredo')->transfer(TransferInput::toUser($this->recipient->user_id, 1, 'x')));
        $this->assertInstanceOf(AuthenticationException::class, $e);
        $this->assertSame(401, $e->status);
        $this->assertNotNull($e->traceId);

        $e = $this->catch(fn () => $client->transfer(TransferInput::toUser($this->recipient->user_id, 99_999, 'x')));
        $this->assertInstanceOf(ValidationException::class, $e);
        $this->assertSame('Saldo insuficiente para a transferência.', $e->getMessage());

        $sender = $this->sender->user()->firstOrFail();
        $sender->forceFill(['email' => 'eu@example.test'])->save();
        $e = $this->catch(fn () => $client->transfer(TransferInput::toKey('EU@example.test', 1, 'x')));
        $this->assertInstanceOf(ValidationException::class, $e);
        $this->assertSame(['to_key'], array_keys($e->errors));

        $key = $client->transfer(TransferInput::toUser($this->recipient->user_id, 100, 'x'))->idempotencyKey;
        $e = $this->catch(fn () => $client->transfer(TransferInput::toUser($this->recipient->user_id, 101, 'x'), $key));
        $this->assertInstanceOf(ConflictException::class, $e);

        $other = Wallet::factory()->create();
        $transfer = $client->transfer(TransferInput::toUser($other->user_id, 100, 'x'));
        $e = $this->catch(fn () => $this->client(as: $other)->refundTransfer($transfer->data->referenceId));
        $this->assertSame(LedgerEdgeException::class, $e::class);
        $this->assertSame(403, $e->status);
    }

    public function test_edge_errors_and_transport_failures(): void
    {
        $e = $this->catch(fn () => $this->stubbed(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '7', 'X-Trace-Id' => str_repeat('a', 32), 'X-Request-Id' => 'r-1'])->getWallet());
        $this->assertInstanceOf(RateLimitException::class, $e);
        $this->assertSame(7, $e->retryAfter);
        $this->assertSame(str_repeat('a', 32), $e->traceId);
        $this->assertSame('r-1', $e->requestId);

        $e = $this->catch(fn () => $this->stubbed(['message' => 'Serviço temporariamente indisponível.'], 503, ['Retry-After' => '15'])
            ->transfer(TransferInput::toUser(2, 1, 'x')));
        $this->assertInstanceOf(ServiceUnavailableException::class, $e);
        $this->assertSame(15, $e->retryAfter);

        $factory = new Factory;
        $factory->fake(['*' => Factory::failedConnection('timeout')]);
        $e = $this->catch(fn () => (new LedgerEdgeClient($factory, 'http://localhost', 't', 's'))->getWallet());
        $this->assertInstanceOf(TransportException::class, $e);
        $this->assertSame(0, $e->status);

        $e = $this->catch(fn () => $this->stubbed(['data' => ['balance_cents' => '10']], 200)->getWallet());
        $this->assertInstanceOf(UnexpectedResponseException::class, $e);
    }

    public function test_degraded_ops_health_is_returned_not_thrown(): void
    {
        $health = [
            'status' => 'degraded',
            'ledger_engine' => ['rust_ffi_loaded' => false, 'engine' => 'php', 'hmac_key_version' => null],
            'outbox' => ['pending' => 0, 'failed' => 2],
            'database' => ['connection' => 'pgsql', 'read_write_split' => true, 'write' => ['ok' => true, 'latency_ms' => 0.4], 'read' => ['ok' => false, 'latency_ms' => null]],
            'checked_at' => '2026-12-13T10:00:00+00:00',
        ];

        $result = $this->stubbed(['data' => $health], 503)->getOpsHealth();

        $this->assertTrue($result->isDegraded());
        $this->assertNull($result->hmacKeyVersion);
        $this->assertFalse($result->databaseReadOk);
        $this->assertSame(2, $result->outboxFailed);
    }

    private function catch(callable $call): LedgerEdgeException
    {
        try {
            $call();
        } catch (LedgerEdgeException $e) {
            return $e;
        }

        $this->fail('Esperava LedgerEdgeException.');
    }
}
