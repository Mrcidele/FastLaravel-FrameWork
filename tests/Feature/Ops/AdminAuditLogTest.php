<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use App\Http\Middleware\AdminAuditMiddleware;
use App\Models\AdminAuditLog;
use App\Models\Wallet;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

final class AdminAuditLogTest extends TestCase
{
    use RefreshDatabase;

    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    public function test_every_ops_route_is_audited(): void
    {
        $ops = array_filter(Route::getRoutes()->getRoutes(), static fn ($route): bool => str_starts_with($route->uri(), 'api/v1/ops/'));

        $this->assertNotEmpty($ops);
        foreach ($ops as $route) {
            $this->assertContains(AdminAuditMiddleware::class, $route->gatherMiddleware(), $route->uri());
        }
    }

    public function test_ops_calls_are_recorded_automatically(): void
    {
        $wallet = Wallet::factory()->create();
        $user = $wallet->user()->firstOrFail();
        Sanctum::actingAs($user);

        $health = $this->getJson(route('api.v1.ops.health'), ['traceparent' => self::TRACEPARENT]);
        $denied = $this->postJson(route('api.v1.ops.wallets.shard', ['walletId' => $wallet->id]), ['shards' => 2])->assertForbidden();

        $user->forceFill(['is_admin' => true])->save();
        $this->postJson(route('api.v1.ops.wallets.shard', ['walletId' => $wallet->id]), ['shards' => 2])->assertCreated();

        $logs = AdminAuditLog::query()->orderBy('id')->get();
        $this->assertCount(3, $logs);

        $this->assertSame([
            'actor_user_id' => $user->id,
            'action' => 'api.v1.ops.health',
            'method' => 'GET',
            'path' => '/api/v1/ops/health',
            'ip_address' => '127.0.0.1',
            'trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736',
            'payload_hash' => hash('sha256', '[]'), // getJson() envia "[]" como corpo
            'status_code' => $health->getStatusCode(),
        ], $logs[0]->only(['actor_user_id', 'action', 'method', 'path', 'ip_address', 'trace_id', 'payload_hash', 'status_code']));
        $this->assertNotNull($logs[0]->created_at);

        $this->assertSame(['api.v1.ops.wallets.shard', 'POST', "/api/v1/ops/wallets/{$wallet->id}/shard", 403, hash('sha256', '{"shards":2}')], [
            $logs[1]->action, $logs[1]->method, $logs[1]->path, $logs[1]->status_code, $logs[1]->payload_hash,
        ]);
        $this->assertSame($denied->headers->get('X-Trace-Id'), $logs[1]->trace_id);
        $this->assertSame(201, $logs[2]->status_code);
    }

    public function test_unauthenticated_calls_are_not_recorded(): void
    {
        $this->getJson(route('api.v1.ops.health'))->assertUnauthorized();

        $this->assertSame(0, AdminAuditLog::query()->count());
    }

    public function test_audit_log_is_immutable_in_eloquent_and_in_the_database(): void
    {
        Sanctum::actingAs(Wallet::factory()->create()->user()->firstOrFail());
        $this->getJson(route('api.v1.ops.health'));
        $log = AdminAuditLog::query()->sole();
        $before = DB::table('admin_audit_logs')->get()->all();

        $this->assertThrows(fn () => $log->forceFill(['status_code' => 599])->save(), LogicException::class);
        $this->assertThrows(fn () => $log->delete(), LogicException::class);

        $driver = DB::getDriverName();
        $statements = [
            'UPDATE admin_audit_logs SET status_code = 200',
            "UPDATE admin_audit_logs SET payload_hash = 'x' WHERE id = {$log->id}",
            "DELETE FROM admin_audit_logs WHERE id = {$log->id}",
            // SQLite não tem TRUNCATE: DELETE sem WHERE dispara o trigger de DELETE.
            $driver === 'pgsql' ? 'TRUNCATE admin_audit_logs' : 'DELETE FROM admin_audit_logs',
        ];
        foreach ($statements as $sql) {
            // Savepoint: no PostgreSQL o erro abortaria a transação do RefreshDatabase.
            $this->assertThrows(fn () => DB::transaction(fn (): bool => DB::statement($sql)), QueryException::class, 'immutable');
        }
        $this->assertThrows(fn () => DB::transaction(fn () => DB::table('admin_audit_logs')->update(['status_code' => 1])), QueryException::class);
        $this->assertThrows(fn () => DB::transaction(fn () => DB::table('admin_audit_logs')->delete()), QueryException::class);

        $this->assertEquals($before, DB::table('admin_audit_logs')->get()->all());
    }
}
