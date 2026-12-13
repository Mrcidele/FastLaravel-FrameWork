<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Models\LedgerEntry;
use App\Models\Wallet;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithSignedApi;
use Tests\TestCase;

final class PayloadSignatureTest extends TestCase
{
    use InteractsWithSignedApi;
    use RefreshDatabase;

    private Wallet $sender;

    private Wallet $recipient;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-13 12:00:00');
        $this->sender = Wallet::factory()->withBalance(10_000)->create();
        $this->recipient = Wallet::factory()->withBalance(0)->create();
        Sanctum::actingAs($this->sender->user()->firstOrFail());
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    private function body(int $amountCents = 2_500): string
    {
        return (string) json_encode(['to_user_id' => $this->recipient->user_id, 'amount_cents' => $amountCents, 'description' => 'Aluguel']);
    }

    /**
     * Envia o corpo bruto exatamente como informado (permite adulterar bytes após assinar).
     *
     * @param  array<string, string>  $headers
     */
    private function rawPost(string $uri, string $body, array $headers): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers + [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'Idempotency-Key' => (string) Str::uuid(),
        ]);

        return $this->call('POST', $uri, [], [], [], $server, $body);
    }

    private function assertRejected(TestResponse $response): void
    {
        $response->assertUnauthorized()->assertExactJson(['message' => 'Assinatura da requisição ausente, expirada ou inválida.']);
        $this->assertSame(0, LedgerEntry::query()->count(), 'Nada pode ser lançado sem assinatura válida.');
    }

    public function test_valid_signature_is_accepted(): void
    {
        $uri = route('api.v1.transfers.store');

        $this->rawPost($uri, $this->body(), $this->signatureHeaders('POST', $uri, $this->body()))->assertCreated();
    }

    public function test_post_signed_sends_a_complete_signed_request_in_one_line(): void
    {
        $this->postSigned(route('api.v1.transfers.store'), ['to_user_id' => $this->recipient->user_id, 'amount_cents' => 2_500, 'description' => 'Aluguel'])
            ->assertCreated();

        $this->assertSame(2, LedgerEntry::query()->count());
    }

    public function test_body_tampered_by_one_byte_is_rejected(): void
    {
        $uri = route('api.v1.transfers.store');
        $headers = $this->signatureHeaders('POST', $uri, $this->body(2_500));

        $tampered = $this->body(2_501);
        $original = $this->body();
        $this->assertSame(strlen($original), strlen($tampered));
        $this->assertSame(1, count(array_diff_assoc(str_split($original), str_split($tampered))), 'difere em exatamente 1 byte');

        $this->assertRejected($this->rawPost($uri, $tampered, $headers));
    }

    public function test_missing_signature_or_timestamp_is_rejected(): void
    {
        $uri = route('api.v1.transfers.store');
        $headers = $this->signatureHeaders('POST', $uri, $this->body());

        $this->assertRejected($this->rawPost($uri, $this->body(), []));
        $this->assertRejected($this->rawPost($uri, $this->body(), ['X-Timestamp' => $headers['X-Timestamp']]));
        $this->assertRejected($this->rawPost($uri, $this->body(), ['X-Signature' => $headers['X-Signature']]));
    }

    public function test_expired_or_future_timestamp_is_rejected(): void
    {
        $uri = route('api.v1.transfers.store');
        $now = CarbonImmutable::now()->getTimestamp();

        $this->assertRejected($this->rawPost($uri, $this->body(), $this->signatureHeaders('POST', $uri, $this->body(), $now - 61)));
        $this->assertRejected($this->rawPost($uri, $this->body(), $this->signatureHeaders('POST', $uri, $this->body(), $now + 61)));

        $this->rawPost($uri, $this->body(), $this->signatureHeaders('POST', $uri, $this->body(), $now - 60))->assertCreated();
    }

    public function test_replayed_request_is_rejected_once_the_window_passes(): void
    {
        $uri = route('api.v1.transfers.store');
        $headers = $this->signatureHeaders('POST', $uri, $this->body());

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(61));

        $this->assertRejected($this->rawPost($uri, $this->body(), $headers));
    }

    public function test_signature_is_bound_to_method_and_path(): void
    {
        $transferUri = route('api.v1.transfers.store');
        $refundUri = route('api.v1.transfers.refund', ['referenceId' => (string) Str::uuid7()]);

        $this->assertRejected($this->rawPost($refundUri, $this->body(), $this->signatureHeaders('POST', $transferUri, $this->body())));
        $this->assertRejected($this->rawPost($transferUri, $this->body(), $this->signatureHeaders('PUT', $transferUri, $this->body())));
    }

    public function test_malformed_headers_and_wrong_secret_are_rejected(): void
    {
        $uri = route('api.v1.transfers.store');
        $headers = $this->signatureHeaders('POST', $uri, $this->body());

        $this->assertRejected($this->rawPost($uri, $this->body(), ['X-Timestamp' => $headers['X-Timestamp'].'.5'] + $headers));
        $this->assertRejected($this->rawPost($uri, $this->body(), ['X-Signature' => substr($headers['X-Signature'], 0, -1)] + $headers));

        config()->set('finance.api_signing_secret', 'outro-segredo');
        $this->assertRejected($this->rawPost($uri, $this->body(), $headers));
    }

    public function test_requests_are_rejected_when_the_secret_is_not_configured(): void
    {
        $uri = route('api.v1.transfers.store');
        $headers = $this->signatureHeaders('POST', $uri, $this->body());

        config()->set('finance.api_signing_secret', '');

        $this->assertRejected($this->rawPost($uri, $this->body(), $headers));
    }

    public function test_refund_route_also_requires_a_signature(): void
    {
        $uri = route('api.v1.transfers.refund', ['referenceId' => (string) Str::uuid7()]);

        $this->assertRejected($this->rawPost($uri, '[]', []));
        $this->rawPost($uri, '[]', $this->signatureHeaders('POST', $uri, '[]'))->assertNotFound();
    }
}
