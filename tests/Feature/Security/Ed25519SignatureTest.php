<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\ApiClient;
use App\Models\Transfer;
use App\Models\Wallet;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithSignedApi;
use Tests\TestCase;

final class Ed25519SignatureTest extends TestCase
{
    use InteractsWithSignedApi;
    use RefreshDatabase;

    private Wallet $sender;

    private Wallet $recipient;

    private ApiClient $client;

    private string $secretKey;

    protected function setUp(): void
    {
        parent::setUp();

        $keypair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($keypair);
        $this->client = ApiClient::query()->create([
            'name' => 'Parceiro',
            'public_key_hex' => bin2hex(sodium_crypto_sign_publickey($keypair)),
            'is_active' => true,
        ]);

        $this->sender = Wallet::factory()->create();
        $this->recipient = Wallet::factory()->create();
        $this->postSigned(route('api.v1.webhooks.deposits'), [
            'external_transaction_id' => 'psp-ed25519',
            'user_id' => $this->sender->user_id,
            'amount_cents' => 100_000,
            'currency' => 'BRL',
        ], signer: 'deposits')->assertCreated();

        Sanctum::actingAs($this->sender->user()->firstOrFail());
    }

    private function body(int $cents = 1_500): string
    {
        return (string) json_encode(['to_user_id' => $this->recipient->user_id, 'amount_cents' => $cents, 'description' => 'ed25519']);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function sendRaw(string $body, array $headers, ?string $uri = null): TestResponse
    {
        return $this->call('POST', $uri ?? route('api.v1.transfers.store'), [], [], [], $this->transformHeadersToServerVars($headers + [
            'Idempotency-Key' => (string) Str::uuid7(),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ]), $body);
    }

    private function signed(string $body, ?string $secretKey = null, ?string $clientId = null, ?int $timestamp = null): array
    {
        return $this->ed25519Headers(
            $clientId ?? $this->client->id, $secretKey ?? $this->secretKey, 'POST', route('api.v1.transfers.store'), $body, $timestamp,
        );
    }

    public function test_valid_ed25519_signature_is_accepted_even_without_the_hmac_secret(): void
    {
        config(['finance.api_signing_secret' => '']);

        $this->sendRaw($this->body(), $this->signed($this->body()))->assertCreated();
        $this->assertSame(1, Transfer::query()->count());

        // Sem X-Client-Id continua sendo HMAC (aqui recusado, porque o segredo foi esvaziado).
        $this->sendRaw($this->body(), $this->signatureHeadersWithoutSecretCheck($this->body()))->assertUnauthorized();
    }

    public function test_hmac_still_works_without_x_client_id(): void
    {
        $this->postSigned(route('api.v1.transfers.store'), json_decode($this->body(), true))->assertCreated();
    }

    public function test_tampered_or_unknown_ed25519_requests_are_rejected(): void
    {
        $body = $this->body();
        $headers = $this->signed($body);
        $message = 'Assinatura da requisição ausente, expirada ou inválida.';

        // Corpo adulterado depois de assinado.
        $this->sendRaw($this->body(99_999), $headers)->assertUnauthorized()->assertJsonPath('message', $message);

        // Um bit trocado na assinatura.
        $flipped = $headers;
        $flipped['X-Signature'] = substr($headers['X-Signature'], 0, -1).dechex(hexdec(substr($headers['X-Signature'], -1)) ^ 1);
        $this->sendRaw($body, $flipped)->assertUnauthorized();

        // Chave de outro par, cliente desconhecido, id malformado, assinatura HMAC com X-Client-Id, expirada.
        $this->sendRaw($body, $this->signed($body, sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())))->assertUnauthorized();
        $this->sendRaw($body, $this->signed($body, clientId: (string) Str::uuid7()))->assertUnauthorized();
        $this->sendRaw($body, ['X-Client-Id' => 'nao-uuid'] + $headers)->assertUnauthorized();
        $this->sendRaw($body, ['X-Client-Id' => $this->client->id] + $this->signatureHeaders('POST', route('api.v1.transfers.store'), $body))->assertUnauthorized();
        $this->sendRaw($body, $this->signed($body, timestamp: CarbonImmutable::now()->subSeconds(61)->getTimestamp()))->assertUnauthorized();

        // Cliente desativado.
        $this->client->forceFill(['is_active' => false])->save();
        $this->sendRaw($body, $this->signed($body))->assertUnauthorized();

        $this->assertSame(0, Transfer::query()->count());
    }

    public function test_partners_cannot_sign_deposits(): void
    {
        $uri = route('api.v1.webhooks.deposits');
        $body = (string) json_encode(['external_transaction_id' => 'psp-forjado', 'user_id' => $this->sender->user_id, 'amount_cents' => 1, 'currency' => 'BRL']);

        $this->sendRaw($body, $this->ed25519Headers($this->client->id, $this->secretKey, 'POST', $uri, $body), $uri)->assertUnauthorized();
    }

    /**
     * HMAC calculado com um segredo fixo, independente do config esvaziado no teste.
     *
     * @return array{X-Timestamp: string, X-Signature: string}
     */
    private function signatureHeadersWithoutSecretCheck(string $body): array
    {
        $timestamp = (string) CarbonImmutable::now()->getTimestamp();

        return [
            'X-Timestamp' => $timestamp,
            'X-Signature' => hash_hmac('sha256', "{$timestamp}.POST./api/v1/transfers.{$body}", 'qualquer'),
        ];
    }
}
