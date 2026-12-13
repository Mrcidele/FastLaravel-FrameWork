<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Enums\Finance\EntryType;
use App\Models\User;
use App\Models\Wallet;
use App\Repositories\Contracts\WalletRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithSignedApi;
use Tests\TestCase;

final class WalletStatementTest extends TestCase
{
    use InteractsWithSignedApi;
    use RefreshDatabase;

    private Wallet $alice;

    private Wallet $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = Wallet::factory()->create();
        $this->bob = Wallet::factory()->create();
    }

    /**
     * Grava lançamentos reais (HMAC encadeado) alternando crédito e débito a partir de um crédito inicial.
     *
     * @return list<string> reference_ids na ordem de gravação
     */
    private function seedEntries(Wallet $wallet, int $credits, int $debits, string $prefix): array
    {
        $repository = $this->app->make(WalletRepositoryInterface::class);
        $references = [];

        DB::transaction(function () use ($repository, $wallet, $credits, $debits, $prefix, &$references): void {
            $locked = $repository->findByUserIdForUpdate($wallet->user_id);
            $this->assertNotNull($locked);

            $types = [...array_fill(0, $credits, EntryType::CREDIT), ...array_fill(0, $debits, EntryType::DEBIT)];
            foreach ($types as $i => $type) {
                $reference = (string) Str::uuid7();
                $repository->appendLedgerEntry($locked, $type, 100, $reference, "{$prefix}-{$i}", "{$prefix} #{$i}");
                $references[] = $reference;
            }
        });

        return $references;
    }

    private function owner(Wallet $wallet): User
    {
        return $wallet->user()->firstOrFail();
    }

    /**
     * @param  array<string, string>  $query
     */
    private function entries(Wallet $as, array $query = []): TestResponse
    {
        Sanctum::actingAs($this->owner($as));

        return $this->getJson(route('api.v1.wallet.entries', $query));
    }

    public function test_wallet_returns_balance_and_currency_of_the_authenticated_user(): void
    {
        $this->seedEntries($this->alice, credits: 3, debits: 1, prefix: 'a');

        Sanctum::actingAs($this->owner($this->alice));
        $this->getJson(route('api.v1.wallet.show'))
            ->assertOk()
            ->assertExactJson(['data' => ['balance_cents' => 200, 'currency' => 'BRL']]);
    }

    public function test_wallet_requires_authentication(): void
    {
        $this->getJson(route('api.v1.wallet.show'))->assertUnauthorized();
        $this->getJson(route('api.v1.wallet.entries'))->assertUnauthorized();
    }

    public function test_user_without_wallet_gets_404(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson(route('api.v1.wallet.show'))->assertNotFound();
        $this->getJson(route('api.v1.wallet.entries'))->assertNotFound();
    }

    public function test_entries_are_paginated_by_cursor_newest_first(): void
    {
        $references = $this->seedEntries($this->alice, credits: 30, debits: 0, prefix: 'a');
        $newestFirst = array_reverse($references);

        $first = $this->entries($this->alice)->assertOk()
            ->assertJsonCount(25, 'data')
            ->assertJsonPath('meta.per_page', 25)
            ->assertJsonPath('meta.prev_cursor', null)
            ->assertJsonStructure(['data' => [['reference_id', 'type', 'amount_cents', 'balance_after_cents', 'description', 'created_at']]]);
        $this->assertSame(array_slice($newestFirst, 0, 25), $first->json('data.*.reference_id'));
        $this->assertSame(3_000, $first->json('data.0.balance_after_cents'));

        $cursor = $first->json('meta.next_cursor');
        $this->assertIsString($cursor);

        $second = $this->entries($this->alice, ['cursor' => $cursor])->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.next_cursor', null);
        $this->assertSame(array_slice($newestFirst, 25), $second->json('data.*.reference_id'));
    }

    public function test_entries_do_not_expose_internal_fields(): void
    {
        $this->seedEntries($this->alice, credits: 1, debits: 0, prefix: 'a');

        $entry = $this->entries($this->alice)->assertOk()->json('data.0');

        $this->assertIsArray($entry);
        $this->assertSame(['reference_id', 'type', 'amount_cents', 'balance_after_cents', 'description', 'created_at'], array_keys($entry));
    }

    public function test_entries_can_be_filtered_by_type(): void
    {
        $this->seedEntries($this->alice, credits: 4, debits: 3, prefix: 'a');

        $debits = $this->entries($this->alice, ['type' => 'debit'])->assertOk()->assertJsonCount(3, 'data');
        $this->assertSame(['debit'], array_values(array_unique($debits->json('data.*.type'))));

        $credits = $this->entries($this->alice, ['type' => ' CREDIT '])->assertOk()->assertJsonCount(4, 'data');
        $this->assertSame(['credit'], array_values(array_unique($credits->json('data.*.type'))));
    }

    public function test_type_filter_is_kept_across_pages(): void
    {
        $this->seedEntries($this->alice, credits: 30, debits: 0, prefix: 'a');
        $this->seedEntries($this->alice, credits: 0, debits: 27, prefix: 'b');

        $first = $this->entries($this->alice, ['type' => 'credit'])->assertOk()->assertJsonCount(25, 'data');
        $this->assertStringContainsString('type=credit', (string) $first->json('links.next'));

        $second = $this->entries($this->alice, ['type' => 'credit', 'cursor' => (string) $first->json('meta.next_cursor')])
            ->assertOk()
            ->assertJsonCount(5, 'data');
        $this->assertSame(['credit'], array_values(array_unique($second->json('data.*.type'))));
    }

    public function test_invalid_filter_or_cursor_returns_422(): void
    {
        $this->seedEntries($this->alice, credits: 1, debits: 0, prefix: 'a');

        $this->entries($this->alice, ['type' => 'refund'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->entries($this->alice, ['cursor' => 'not-a-cursor'])->assertUnprocessable()->assertJsonValidationErrors('cursor');

        $forged = rtrim(strtr(base64_encode('{"_pointsToNextItems":true}'), '+/', '-_'), '=');
        $this->entries($this->alice, ['cursor' => $forged])->assertUnprocessable()->assertJsonValidationErrors('cursor');
    }

    public function test_users_never_see_each_others_entries(): void
    {
        $aliceRefs = $this->seedEntries($this->alice, credits: 3, debits: 0, prefix: 'a');
        $bobRefs = $this->seedEntries($this->bob, credits: 30, debits: 0, prefix: 'b');

        $alice = $this->entries($this->alice)->assertOk()->assertJsonCount(3, 'data');
        $this->assertSame(array_reverse($aliceRefs), $alice->json('data.*.reference_id'));

        // Um cursor obtido por Bob não dá a Alice acesso às linhas dele: o escopo continua sendo a carteira dela.
        $bobCursor = (string) $this->entries($this->bob)->json('meta.next_cursor');
        $leak = $this->entries($this->alice, ['cursor' => $bobCursor])->assertOk();
        $this->assertSame([], array_intersect($bobRefs, $leak->json('data.*.reference_id')));
        $this->assertSame(array_reverse($aliceRefs), $leak->json('data.*.reference_id'));

        // Parâmetros extras de identificação são ignorados.
        $spoofed = $this->entries($this->alice, ['user_id' => (string) $this->bob->user_id, 'wallet_id' => (string) $this->bob->id]);
        $this->assertSame(array_reverse($aliceRefs), $spoofed->json('data.*.reference_id'));

        Sanctum::actingAs($this->owner($this->alice));
        $this->getJson(route('api.v1.wallet.show'))->assertJsonPath('data.balance_cents', 300);
    }

    public function test_wallet_routes_have_their_own_rate_limit(): void
    {
        $this->seedEntries($this->alice, credits: 1, debits: 0, prefix: 'a');
        Sanctum::actingAs($this->owner($this->alice));

        for ($i = 0; $i < 60; $i++) {
            $this->getJson(route('api.v1.wallet.show'))->assertOk();
        }
        $this->getJson(route('api.v1.wallet.entries'))->assertTooManyRequests();

        // O contador das transferências não foi consumido pelas consultas.
        $this->signedPostJson(route('api.v1.transfers.store'), [
            'to_user_id' => $this->bob->user_id,
            'amount_cents' => 50,
            'description' => 'Teste',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    }
}
