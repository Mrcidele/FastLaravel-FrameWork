<?php

declare(strict_types=1);

namespace Tests\Feature\Dev;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

final class GenerateSignedCurlCommandTest extends TestCase
{
    private const string BODY = '{"to_user_id":2,"amount_cents":1500,"description":"Aluguel"}';

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function curl(array $arguments): string
    {
        $this->assertSame(0, Artisan::call('dev:signed-curl', $arguments));

        return Artisan::output();
    }

    private function header(string $curl, string $name): string
    {
        $this->assertSame(1, preg_match("/-H '{$name}: ([^']+)'/", $curl, $m), "{$name} ausente");

        return $m[1];
    }

    public function test_prints_a_curl_with_a_valid_signature(): void
    {
        CarbonImmutable::setTestNow('2026-12-13 12:00:00');

        $curl = $this->curl(['method' => 'post', 'path' => 'api/v1/transfers', 'jsonPayload' => self::BODY, '--token' => '1|abc']);

        $timestamp = $this->header($curl, 'X-Timestamp');
        $this->assertSame((string) CarbonImmutable::now()->getTimestamp(), $timestamp);
        $this->assertSame(
            hash_hmac('sha256', "{$timestamp}.POST./api/v1/transfers.".self::BODY, 'testing-api-signing-secret'),
            $this->header($curl, 'X-Signature'),
        );
        $this->assertTrue(Str::isUuid($this->header($curl, 'Idempotency-Key')));
        $this->assertSame('Bearer 1|abc', $this->header($curl, 'Authorization'));
        $this->assertStringContainsString("curl -sS -X POST 'http://127.0.0.1:8080/api/v1/transfers'", $curl);
        $this->assertStringContainsString("--data-raw '".self::BODY."'", $curl);
    }

    public function test_query_string_is_not_part_of_the_signed_path_and_body_may_be_empty(): void
    {
        $curl = $this->curl(['method' => 'GET', 'path' => '/api/v1/wallet/entries?type=debit', '--url' => 'http://localhost:9000/']);

        $timestamp = $this->header($curl, 'X-Timestamp');
        $this->assertSame(hash_hmac('sha256', "{$timestamp}.GET./api/v1/wallet/entries.", 'testing-api-signing-secret'), $this->header($curl, 'X-Signature'));
        $this->assertStringContainsString("'http://localhost:9000/api/v1/wallet/entries?type=debit'", $curl);
        $this->assertStringNotContainsString('--data-raw', $curl);
        $this->assertStringNotContainsString('Authorization', $curl);
    }

    public function test_payload_with_quotes_is_shell_escaped(): void
    {
        $body = '{"description":"it\'s ok"}';
        $curl = $this->curl(['method' => 'POST', 'path' => '/api/v1/transfers', 'jsonPayload' => $body]);

        $this->assertStringContainsString("--data-raw '{\"description\":\"it'\\''s ok\"}'", $curl);
    }

    public function test_rejects_invalid_input_missing_secret_and_production(): void
    {
        $this->artisan('dev:signed-curl', ['method' => 'POST', 'path' => '/x', 'jsonPayload' => '{invalid'])->assertExitCode(2);
        $this->artisan('dev:signed-curl', ['method' => 'PO ST', 'path' => '/x'])->assertExitCode(2);

        config()->set('finance.api_signing_secret', '');
        $this->artisan('dev:signed-curl', ['method' => 'POST', 'path' => '/x'])->assertFailed();

        config()->set('finance.api_signing_secret', 'segredo');
        $this->app['env'] = 'production';
        $this->artisan('dev:signed-curl', ['method' => 'POST', 'path' => '/x'])->expectsOutputToContain('produção')->assertFailed();
    }
}
