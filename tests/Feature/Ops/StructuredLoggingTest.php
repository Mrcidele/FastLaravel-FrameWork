<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use App\Logging\Ops\StructuredContextProcessor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;

final class StructuredLoggingTest extends TestCase
{
    use RefreshDatabase;

    private const string TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    private string $stream;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stream = (string) tempnam(sys_get_temp_dir(), 'json-log-');
        config(['logging.channels.json_structured.handler_with.stream' => $this->stream]);
        putenv(StructuredContextProcessor::ENV.'=http');

        Route::middleware(['api', 'auth:sanctum'])->post('/api/__log-probe', function () {
            Log::channel('json_structured')->info('Transferência {reference} recebida.', ['reference' => 'ref-1']);

            return response()->noContent();
        });
        Route::middleware('api')->get('/api/__log-probe-guest', function () {
            Log::channel('json_structured')->warning('guest');

            return response()->noContent();
        });
    }

    protected function tearDown(): void
    {
        putenv(StructuredContextProcessor::ENV);
        @unlink($this->stream);

        parent::tearDown();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lines(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->stream)));

        return array_values(array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
    }

    public function test_writes_one_json_line_with_trace_id_execution_and_user_id_only(): void
    {
        $user = User::factory()->create(['email' => 'pessoa@example.com']);
        $token = $user->createToken('t')->plainTextToken;

        $this->postJson('/api/__log-probe', [], [
            'Authorization' => "Bearer {$token}",
            'traceparent' => '00-'.self::TRACE_ID.'-00f067aa0ba902b7-01',
        ])->assertNoContent()->assertHeader('X-Trace-Id', self::TRACE_ID);

        $raw = (string) file_get_contents($this->stream);
        $this->assertStringNotContainsString('pessoa@example.com', $raw);
        $this->assertStringNotContainsString($token, $raw);

        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertSame('Transferência ref-1 recebida.', $lines[0]['message']);
        $this->assertSame('INFO', $lines[0]['level_name']);
        $this->assertSame(['trace_id' => self::TRACE_ID, 'reference' => 'ref-1'], $lines[0]['context']);
        $this->assertSame(['execution' => 'http', 'user_id' => $user->id], $lines[0]['extra']);
        $this->assertArrayHasKey('datetime', $lines[0]);
    }

    public function test_guests_have_no_user_id(): void
    {
        $this->getJson('/api/__log-probe-guest')->assertNoContent();

        $lines = $this->lines();
        $this->assertCount(1, $lines);
        $this->assertSame(['execution' => 'http'], $lines[0]['extra']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $lines[0]['context']['trace_id']);
    }

    public function test_the_user_of_a_previous_request_does_not_leak(): void
    {
        $token = User::factory()->create()->createToken('t')->plainTextToken;
        $this->postJson('/api/__log-probe', [], ['Authorization' => "Bearer {$token}"])->assertNoContent();

        // Mesmo processo e mesmo canal (como no Octane): o guard é esquecido entre requisições.
        $this->app->make('auth')->forgetGuards();
        $this->getJson('/api/__log-probe-guest')->assertNoContent();

        $lines = $this->lines();
        $this->assertArrayHasKey('user_id', $lines[0]['extra']);
        $this->assertArrayNotHasKey('user_id', $lines[1]['extra']);
    }

    public function test_detects_the_execution_channel(): void
    {
        $cases = [
            [null, false, [], 'http'],
            [null, true, ['artisan', 'queue:work', '--sleep=1'], 'queue'],
            [null, true, ['artisan', 'queue:listen'], 'queue'],
            [null, true, ['artisan', 'schedule:work'], 'scheduler'],
            [null, true, ['artisan', 'schedule:run'], 'scheduler'],
            [null, true, ['artisan', 'octane:start'], 'http'],
            [null, true, ['artisan', 'serve'], 'http'],
            [null, true, ['artisan', 'finance:process-outbox'], 'cli'],
            [null, true, [], 'cli'],
            // Comandos agendados rodam em subprocesso: o supervisord fixa o canal por variável de ambiente.
            ['scheduler', true, ['artisan', 'finance:process-outbox'], 'scheduler'],
            ['queue', false, [], 'queue'],
            ['inválido', true, ['artisan', 'queue:work'], 'queue'],
        ];

        foreach ($cases as [$forced, $console, $argv, $expected]) {
            $this->assertSame($expected, StructuredContextProcessor::detectExecution($forced, $console, $argv), json_encode($argv) ?: '');
        }
    }

    public function test_processor_keeps_existing_extra_and_works_without_auth(): void
    {
        putenv(StructuredContextProcessor::ENV); // sem a variável, o canal vem do argv
        $processor = new StructuredContextProcessor($this->app, ['artisan', 'queue:work']);
        $record = new LogRecord(new \DateTimeImmutable, 'testing', Level::Info, 'x', extra: ['memory' => 1]);

        $this->assertSame(['memory' => 1, 'execution' => 'queue'], $processor($record)->extra);
    }
}
