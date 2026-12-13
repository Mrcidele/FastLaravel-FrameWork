<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use App\DTOs\Finance\DepositWebhookPayloadDTO;
use App\DTOs\Ops\DatabaseConnectionStatusDTO;
use App\Enums\Finance\WebhookEvent;
use App\Models\User;
use App\Repositories\Contracts\DatabaseHealthRepositoryInterface;
use App\Repositories\Contracts\OutboxWebhookRepositoryInterface;
use App\Services\Rust\RustLedgerBridge;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class OpsHealthTest extends TestCase
{
    use RefreshDatabase;

    private function enqueue(int $count): void
    {
        $outbox = $this->app->make(OutboxWebhookRepositoryInterface::class);
        for ($i = 0; $i < $count; $i++) {
            $outbox->enqueue(WebhookEvent::DEPOSIT_COMPLETED, new DepositWebhookPayloadDTO(
                (string) Str::uuid7(), "ext-{$i}", 1, 100, 'BRL', CarbonImmutable::now()->toIso8601String(),
            ), CarbonImmutable::now());
        }
    }

    public function test_requires_authentication(): void
    {
        $this->getJson(route('api.v1.ops.health'))->assertUnauthorized();
    }

    public function test_reports_engine_key_version_outbox_and_database(): void
    {
        $this->enqueue(3);
        $outbox = $this->app->make(OutboxWebhookRepositoryInterface::class);
        $failed = $outbox->enqueue(WebhookEvent::DEPOSIT_COMPLETED, new DepositWebhookPayloadDTO(
            (string) Str::uuid7(), 'ext-failed', 1, 100, 'BRL', CarbonImmutable::now()->toIso8601String(),
        ), CarbonImmutable::now());
        $outbox->markFailed($failed, 'HTTP 500');

        Sanctum::actingAs(User::factory()->create());
        $bridge = $this->app->make(RustLedgerBridge::class);

        $this->getJson(route('api.v1.ops.health'))
            ->assertOk()
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.ledger_engine.rust_ffi_loaded', $bridge->isNative())
            ->assertJsonPath('data.ledger_engine.engine', $bridge->engine())
            ->assertJsonPath('data.ledger_engine.hmac_key_version', (int) config('finance.ledger.hmac_current_version'))
            ->assertJsonPath('data.outbox.pending', 3)
            ->assertJsonPath('data.outbox.failed', 1)
            ->assertJsonPath('data.database.connection', config('database.default'))
            ->assertJsonPath('data.database.read_write_split', config('database.default') === 'pgsql')
            ->assertJsonPath('data.database.write.ok', true)
            ->assertJsonPath('data.database.read.ok', true)
            ->assertJsonStructure(['data' => ['database' => ['write' => ['latency_ms'], 'read' => ['latency_ms']], 'checked_at']]);
    }

    public function test_unreachable_database_is_degraded_without_leaking_errors(): void
    {
        $this->app->instance(DatabaseHealthRepositoryInterface::class, new class implements DatabaseHealthRepositoryInterface
        {
            public function connectionName(): string
            {
                return 'pgsql';
            }

            public function hasReadWriteSplit(): bool
            {
                return true;
            }

            public function probe(bool $write): DatabaseConnectionStatusDTO
            {
                return $write ? new DatabaseConnectionStatusDTO(true, 0.4) : DatabaseConnectionStatusDTO::down();
            }
        });
        Sanctum::actingAs(User::factory()->create());

        $this->getJson(route('api.v1.ops.health'))
            ->assertStatus(503)
            ->assertJsonPath('data.status', 'degraded')
            ->assertJsonPath('data.database.read', ['ok' => false, 'latency_ms' => null]);
    }

    public function test_missing_active_hmac_key_is_degraded(): void
    {
        config()->set('finance.ledger.hmac_current_version', 99);
        $this->app->forgetInstance(RustLedgerBridge::class);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson(route('api.v1.ops.health'))
            ->assertStatus(503)
            ->assertJsonPath('data.status', 'degraded')
            ->assertJsonPath('data.ledger_engine.hmac_key_version', null);
    }
}
