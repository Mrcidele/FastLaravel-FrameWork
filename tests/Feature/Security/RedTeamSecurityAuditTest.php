<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Console\Commands\Finance\ReconcileWalletsCommand;
use App\DTOs\Finance\ProcessDepositDTO;
use App\Enums\Finance\ChainVerificationStatus;
use App\Enums\Finance\PaymentStatus;
use App\Events\Finance\LedgerChainViolationDetected;
use App\Events\Finance\WalletDiscrepancyDetected;
use App\Exceptions\Finance\InvalidRecipientKeyException;
use App\Http\Middleware\VerifyPayloadSignatureMiddleware;
use App\Models\LedgerEntry;
use App\Models\Transfer;
use App\Models\User;
use App\Models\Wallet;
use App\Repositories\Contracts\WalletRepositoryInterface;
use App\Services\Finance\ProcessDepositService;
use App\Services\Finance\ReconcileWalletsService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Red team: cada teste reproduz um ataque real contra a API ou o banco e exige bloqueio ou detecção.
 * As requisições usam tokens Sanctum de verdade e bytes crus (o atacante controla o corpo exato).
 */
final class RedTeamSecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    private const string NOW = '2026-12-13 12:00:00';

    private const int INITIAL_CENTS = 100_000;

    private const string SIGNATURE_REJECTED = 'Assinatura da requisição ausente, expirada ou inválida.';

    private const string TRANSFERS = '/api/v1/transfers';

    private User $alice;

    private User $bob;

    private string $aliceToken;

    private string $bobToken;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(self::NOW);
        [$this->alice, $this->aliceToken] = $this->account('alice@redteam.test');
        [$this->bob, $this->bobToken] = $this->account('bob@redteam.test');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * Conta com carteira e saldo inicial gravado pelo ledger (depósito), como em produção.
     *
     * @return array{0: User, 1: string}
     */
    private function account(string $email): array
    {
        $user = User::factory()->create(['email' => $email]);
        $this->app->make(WalletRepositoryInterface::class)->firstOrCreateForUser($user->id, 'BRL');
        $this->app->make(ProcessDepositService::class)->execute(
            new ProcessDepositDTO("redteam-{$user->id}", $user->id, self::INITIAL_CENTS, 'BRL'),
        );

        return [$user, $user->createToken('redteam')->plainTextToken];
    }

    private function wallet(User $user): Wallet
    {
        return Wallet::query()->where('user_id', $user->id)->firstOrFail();
    }

    private function transferBody(int $toUserId, int $amountCents, string $description = 'Aluguel'): string
    {
        return (string) json_encode(['to_user_id' => $toUserId, 'amount_cents' => $amountCents, 'description' => $description]);
    }

    /**
     * Requisição como o cliente a montaria: assinada sobre o corpo e o path exatos, no instante $timestamp.
     *
     * @return array{method: string, uri: string, body: string, headers: array<string, string>}
     */
    private function capture(string $token, string $uri, string $body, ?int $timestamp = null, string $method = 'POST'): array
    {
        $secret = config(VerifyPayloadSignatureMiddleware::SECRETS['api']);
        $this->assertIsString($secret);
        $timestamp = (string) ($timestamp ?? CarbonImmutable::now()->getTimestamp());

        return [
            'method' => $method,
            'uri' => $uri,
            'body' => $body,
            'headers' => [
                'Authorization' => "Bearer {$token}",
                'Idempotency-Key' => (string) Str::uuid7(),
                'X-Timestamp' => $timestamp,
                'X-Signature' => VerifyPayloadSignatureMiddleware::sign($secret, $timestamp, $method, $uri, $body),
            ],
        ];
    }

    /**
     * Reenvia os bytes exatamente como capturados (ou adulterados pelo atacante).
     *
     * @param  array{method: string, uri: string, body: string, headers: array<string, string>}  $request
     * @return TestResponse<Response>
     */
    private function deliver(array $request): TestResponse
    {
        // Sem isso o guard do Sanctum guardaria o usuário da requisição anterior do mesmo teste.
        $this->app->make('auth')->forgetGuards();
        $server = $this->transformHeadersToServerVars($request['headers'] + [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ]);

        return $this->call($request['method'], $request['uri'], [], [], [], $server, $request['body']);
    }

    /**
     * @return TestResponse<Response>
     */
    private function getAs(string $token, string $uri): TestResponse
    {
        $this->app->make('auth')->forgetGuards();

        return $this->getJson($uri, ['Authorization' => "Bearer {$token}"]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ledgerSnapshot(): array
    {
        return DB::table('ledger_entries')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    }

    private function assertNoMoneyMoved(int $expectedEntries = 2): void
    {
        $this->assertSame($expectedEntries, LedgerEntry::query()->count());
        $this->assertSame(self::INITIAL_CENTS, $this->wallet($this->alice)->balance_cents);
        $this->assertSame(self::INITIAL_CENTS, $this->wallet($this->bob)->balance_cents);
    }

    // ---------------------------------------------------------------------------------------------
    // 1. Replay

    public function test_replay_attack_is_rejected_once_the_60_second_window_passes(): void
    {
        $captured = $this->capture($this->aliceToken, self::TRANSFERS, $this->transferBody($this->bob->id, 2_500));
        $reference = $this->deliver($captured)->assertCreated()->json('data.reference_id');
        $this->assertIsString($reference);

        // Dentro da janela, a repetição byte a byte é contida pela Idempotency-Key: mesmo resultado, nada novo.
        CarbonImmutable::setTestNow(CarbonImmutable::parse(self::NOW)->addSeconds(30));
        $this->deliver($captured)->assertOk()->assertJsonPath('data.reference_id', $reference);

        // Após 61s: o mesmo pacote, com outra Idempotency-Key ou não, é recusado pela assinatura.
        CarbonImmutable::setTestNow(CarbonImmutable::parse(self::NOW)->addSeconds(61));
        $this->deliver($captured)->assertUnauthorized()->assertExactJson(['message' => self::SIGNATURE_REJECTED]);
        $fresh = $captured;
        $fresh['headers']['Idempotency-Key'] = (string) Str::uuid7();
        $this->deliver($fresh)->assertUnauthorized()->assertExactJson(['message' => self::SIGNATURE_REJECTED]);

        // Pacote interceptado e nunca entregue, injetado depois da janela.
        $intercepted = $this->capture($this->aliceToken, self::TRANSFERS, $this->transferBody($this->bob->id, 9_999), CarbonImmutable::parse(self::NOW)->getTimestamp());
        $this->deliver($intercepted)->assertUnauthorized();

        // Assinado com relógio adiantado (pré-assinatura para uso futuro): também fora da janela.
        CarbonImmutable::setTestNow(self::NOW);
        $preSigned = $this->capture($this->aliceToken, self::TRANSFERS, $this->transferBody($this->bob->id, 7_777), CarbonImmutable::parse(self::NOW)->addSeconds(61)->getTimestamp());
        $this->deliver($preSigned)->assertUnauthorized();

        $this->assertSame(1, Transfer::query()->count(), 'O dinheiro se move uma única vez.');
        $this->assertSame(self::INITIAL_CENTS - 2_500, $this->wallet($this->alice)->balance_cents);
        $this->assertSame(self::INITIAL_CENTS + 2_500, $this->wallet($this->bob)->balance_cents);
    }

    // ---------------------------------------------------------------------------------------------
    // 2. Bit-flipping / tampering

    public function test_bit_flipping_any_signed_byte_is_rejected(): void
    {
        $original = $this->capture($this->aliceToken, self::TRANSFERS, $this->transferBody($this->bob->id, 2_500));

        $flipLastHex = static function (string $hex): string {
            $last = $hex[-1] === '0' ? '1' : '0';

            return substr($hex, 0, -1).$last;
        };

        $attacks = [
            'amount_cents +1 centavo' => ['body' => str_replace('"amount_cents":2500', '"amount_cents":2501', $original['body'])],
            'amount_cents -1 centavo' => ['body' => str_replace('"amount_cents":2500', '"amount_cents":2499', $original['body'])],
            'destino trocado' => ['body' => str_replace('"to_user_id":'.$this->bob->id, '"to_user_id":'.$this->alice->id, $original['body'])],
            'descrição alterada' => ['body' => str_replace('Aluguel', 'Aluguem', $original['body'])],
            'byte a mais no corpo' => ['body' => $original['body'].' '],
            'último bit da assinatura' => ['headers' => ['X-Signature' => $flipLastHex($original['headers']['X-Signature'])]],
            'timestamp +1s' => ['headers' => ['X-Timestamp' => (string) ((int) $original['headers']['X-Timestamp'] + 1)]],
            'rota de saque' => ['uri' => '/api/v1/withdrawals'],
        ];

        foreach ($attacks as $name => $change) {
            $tampered = $original;
            $tampered['body'] = $change['body'] ?? $original['body'];
            $tampered['uri'] = $change['uri'] ?? $original['uri'];
            $tampered['headers'] = ($change['headers'] ?? []) + $original['headers'];
            $this->assertNotEquals($original, $tampered, $name);

            $response = $this->deliver($tampered);
            $this->assertSame(401, $response->status(), "Ataque aceito: {$name}");
            $this->assertSame(['message' => self::SIGNATURE_REJECTED], $response->json(), $name);
        }

        $this->assertNoMoneyMoved();

        // Controle: o pacote original, intocado, era válido.
        $this->deliver($original)->assertCreated()->assertJsonPath('data.amount_cents', 2_500);
    }

    // ---------------------------------------------------------------------------------------------
    // 3. IDOR e enumeração

    public function test_idor_and_enumeration_are_blocked(): void
    {
        $reference = $this->deliver($this->capture($this->aliceToken, self::TRANSFERS, $this->transferBody($this->bob->id, 2_500)))
            ->assertCreated()->json('data.reference_id');
        $this->assertIsString($reference);
        [, $malloryToken] = $this->account('mallory@redteam.test');

        // Estorno de transferência alheia: nem o destinatário nem um terceiro.
        $refundUri = self::TRANSFERS."/{$reference}/refund";
        foreach ([$this->bobToken, $malloryToken] as $token) {
            $this->deliver($this->capture($token, $refundUri, '{}'))->assertForbidden();
        }
        $this->deliver($this->capture($malloryToken, self::TRANSFERS.'/'.Str::uuid7().'/refund', '{}'))->assertNotFound();
        $this->assertSame(PaymentStatus::COMPLETED, Transfer::query()->where('reference_id', $reference)->firstOrFail()->status);

        // Consulta da transferência alheia por id: não existe rota que receba id de transferência ou carteira.
        $this->getAs($this->bobToken, self::TRANSFERS."/{$reference}")->assertNotFound();
        $aliceWallet = $this->wallet($this->alice);
        $this->getAs($malloryToken, "/api/v1/wallet?wallet_id={$aliceWallet->id}&user_id={$this->alice->id}")
            ->assertOk()->assertExactJson(['data' => ['balance_cents' => self::INITIAL_CENTS, 'currency' => 'BRL']]);

        // Extrato: parâmetros forjados são ignorados e só aparecem lançamentos do próprio usuário.
        $entries = $this->getAs($this->bobToken, "/api/v1/wallet/entries?wallet_id={$aliceWallet->id}&user_id={$this->alice->id}")
            ->assertOk()->json('data');
        $this->assertIsArray($entries);
        $bobAmounts = LedgerEntry::query()->where('wallet_id', $this->wallet($this->bob)->id)->orderByDesc('id')->pluck('balance_after_cents')->all();
        $this->assertSame($bobAmounts, array_column($entries, 'balance_after_cents'));
        $this->assertNotContains(self::INITIAL_CENTS - 2_500, array_column($entries, 'balance_after_cents'), 'Saldo da Alice vazou no extrato do Bob.');
        // Cursor forjado apontando para além do último lançamento de todos: o escopo continua sendo a carteira do Bob.
        $forged = (new Cursor(['id' => (int) LedgerEntry::query()->max('id') + 1, 'wallet_id' => $aliceWallet->id], true))->encode();
        $page = $this->getAs($this->bobToken, "/api/v1/wallet/entries?cursor={$forged}")->assertOk()->json('data');
        $this->assertIsArray($page);
        $this->assertSame($bobAmounts, array_column($page, 'balance_after_cents'));
        $this->getAs($this->bobToken, '/api/v1/wallet/entries?cursor=forjado')->assertUnprocessable();

        // Enumeração por chave: inexistente, sem carteira e ambígua devolvem o mesmo 422, sem id.
        User::factory()->create(['email' => 'sem.carteira@redteam.test', 'phone' => '21977776666']);
        User::factory()->count(2)->create(['phone' => '31966665555']);
        $bodies = [];
        foreach (['ninguem@redteam.test', 'sem.carteira@redteam.test', '21977776666', '31966665555', '11900000000'] as $key) {
            $body = (string) json_encode(['to_key' => $key, 'amount_cents' => 100, 'description' => 'x']);
            $response = $this->deliver($this->capture($this->aliceToken, self::TRANSFERS, $body))->assertUnprocessable();
            $bodies[] = $response->getContent();
        }
        $this->assertSame([(string) json_encode(['message' => InvalidRecipientKeyException::MESSAGE])], array_values(array_unique($bodies)));

        $this->assertSame(self::INITIAL_CENTS - 2_500, $this->wallet($this->alice)->balance_cents);
        $this->assertSame(1, Transfer::query()->count());
    }

    // ---------------------------------------------------------------------------------------------
    // 4. SQL direto no ledger

    public function test_direct_sql_update_delete_and_truncate_are_blocked_by_database_triggers(): void
    {
        $driver = DB::getDriverName();
        $this->assertContains($driver, ['sqlite', 'pgsql'], "Sem triggers de imutabilidade para o driver {$driver}.");
        $this->deliver($this->capture($this->aliceToken, self::TRANSFERS, $this->transferBody($this->bob->id, 2_500)))->assertCreated();
        $before = $this->ledgerSnapshot();
        $target = (int) $before[0]['id'];

        $statements = [
            'UPDATE ledger_entries SET amount_cents = amount_cents + 1',
            "UPDATE ledger_entries SET balance_after_cents = 999999999 WHERE id = {$target}",
            "UPDATE ledger_entries SET entry_hash = NULL WHERE id = {$target}",
            "DELETE FROM ledger_entries WHERE id = {$target}",
            // SQLite não tem TRUNCATE: o equivalente é DELETE sem WHERE (a otimização de truncate é desligada por triggers).
            $driver === 'pgsql' ? 'TRUNCATE ledger_entries' : 'DELETE FROM ledger_entries',
        ];
        if ($driver === 'pgsql') {
            array_push(
                $statements,
                'TRUNCATE ledger_entries RESTART IDENTITY CASCADE',
                'TRUNCATE ledger_entries_default',
                'DELETE FROM ledger_entry_idempotency_keys',
                'UPDATE ledger_entry_idempotency_keys SET idempotency_key = idempotency_key',
            );
        }

        foreach ($statements as $sql) {
            try {
                DB::transaction(fn (): bool => DB::statement($sql));
                $this->fail("SQL não foi bloqueado: {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('immutable', $e->getMessage(), $sql);
            }
        }

        try {
            DB::transaction(fn () => DB::table('ledger_entries')->truncate());
            $this->fail('Query Builder truncate() não foi bloqueado.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        // Camada Eloquent: mesmo sem passar pelo banco.
        $entry = LedgerEntry::query()->findOrFail($target);
        foreach (['update' => fn () => $entry->update(['amount_cents' => 1]), 'delete' => fn () => $entry->delete()] as $operation => $attack) {
            try {
                $attack();
                $this->fail("Eloquent {$operation} não foi bloqueado.");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame($before, $this->ledgerSnapshot(), 'Nenhum byte do ledger pode mudar.');
    }

    // ---------------------------------------------------------------------------------------------
    // 5. Adulteração silenciosa de saldo e da cadeia

    public function test_balance_changed_without_a_ledger_entry_is_detected(): void
    {
        Event::fake([WalletDiscrepancyDetected::class, LedgerChainViolationDetected::class]);
        $this->deliver($this->capture($this->aliceToken, self::TRANSFERS, $this->transferBody($this->bob->id, 2_500)))->assertCreated();
        $service = $this->app->make(ReconcileWalletsService::class);
        $this->assertTrue($service->execute()->isClean(), 'Linha de base precisa estar íntegra.');

        // wallets não tem trigger: o atacante credita 1 centavo sem lançamento.
        $bobWallet = $this->wallet($this->bob);
        DB::table('wallets')->where('id', $bobWallet->id)->increment('balance_cents');

        $report = $service->execute();

        $this->assertSame(1, $report->discrepanciesCount);
        $snapshot = $report->discrepancies[0];
        $this->assertSame([$bobWallet->id, self::INITIAL_CENTS + 2_501, self::INITIAL_CENTS + 2_500, 1], [
            $snapshot->walletId, $snapshot->storedBalanceCents, $snapshot->ledgerBalanceCents, $snapshot->differenceCents(),
        ]);
        Event::assertDispatched(WalletDiscrepancyDetected::class, fn (WalletDiscrepancyDetected $e): bool => $e->snapshot->walletId === $bobWallet->id);

        $this->artisan(ReconcileWalletsCommand::class, ['--sync' => true])
            ->expectsOutputToContain('Divergências encontradas: 1')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_broken_intermediate_hash_is_detected_even_with_consistent_balances(): void
    {
        Event::fake([WalletDiscrepancyDetected::class, LedgerChainViolationDetected::class]);
        foreach ([1_000, 2_000, 3_000] as $cents) {
            $this->deliver($this->capture($this->aliceToken, self::TRANSFERS, $this->transferBody($this->bob->id, $cents)))->assertCreated();
        }
        $aliceWallet = $this->wallet($this->alice);
        $middle = LedgerEntry::query()->where('wallet_id', $aliceWallet->id)->orderBy('id')->skip(2)->firstOrFail();
        $service = $this->app->make(ReconcileWalletsService::class);
        $this->assertTrue($service->execute()->isClean());

        // Atacante com DDL (dono do schema) derruba as triggers e reescreve um elo do meio da cadeia.
        $on = DB::getDriverName() === 'pgsql' ? ' ON ledger_entries' : '';
        DB::unprepared("DROP TRIGGER ledger_entries_prevent_update{$on};");
        DB::table('ledger_entries')->where('id', $middle->id)->update(['entry_hash' => hash('sha256', 'forjado')]);

        $report = $service->execute(chunkSize: 2);

        $this->assertSame(0, $report->discrepanciesCount, 'Os saldos continuam batendo: só a cadeia denuncia.');
        $this->assertSame([[$aliceWallet->id, ChainVerificationStatus::HASH_MISMATCH, $middle->id]], array_map(
            static fn ($v): array => [$v->walletId, $v->status, $v->entryId], $report->chainViolations,
        ));
        Event::assertDispatched(LedgerChainViolationDetected::class, fn (LedgerChainViolationDetected $e): bool => $e->violation->entryId === $middle->id);

        $this->artisan(ReconcileWalletsCommand::class, ['--sync' => true])
            ->expectsOutputToContain('Cadeias de hash violadas: 1')
            ->assertExitCode(Command::FAILURE);
    }
}
