<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk;

use Closure;
use FastLaravel\LedgerSdk\Exceptions\AuthenticationException;
use FastLaravel\LedgerSdk\Exceptions\ConflictException;
use FastLaravel\LedgerSdk\Exceptions\LedgerEdgeException;
use FastLaravel\LedgerSdk\Exceptions\RateLimitException;
use FastLaravel\LedgerSdk\Exceptions\ServiceUnavailableException;
use FastLaravel\LedgerSdk\Exceptions\TransportException;
use FastLaravel\LedgerSdk\Exceptions\UnexpectedResponseException;
use FastLaravel\LedgerSdk\Exceptions\ValidationException;
use FastLaravel\LedgerSdk\Models\AccountLimits;
use FastLaravel\LedgerSdk\Models\EntryType;
use FastLaravel\LedgerSdk\Models\Exchange;
use FastLaravel\LedgerSdk\Models\ExchangeInput;
use FastLaravel\LedgerSdk\Models\LedgerEntryPage;
use FastLaravel\LedgerSdk\Models\LimitsInput;
use FastLaravel\LedgerSdk\Models\OpsHealth;
use FastLaravel\LedgerSdk\Models\Refund;
use FastLaravel\LedgerSdk\Models\ScheduledTransfer;
use FastLaravel\LedgerSdk\Models\ScheduledTransferInput;
use FastLaravel\LedgerSdk\Models\ScheduledTransferPage;
use FastLaravel\LedgerSdk\Models\Transfer;
use FastLaravel\LedgerSdk\Models\TransferInput;
use FastLaravel\LedgerSdk\Models\Wallet;
use FastLaravel\LedgerSdk\Models\WalletShards;
use FastLaravel\LedgerSdk\Models\Withdrawal;
use FastLaravel\LedgerSdk\Models\WithdrawalInput;
use FastLaravel\LedgerSdk\Models\WriteResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;

/**
 * Cliente da API /api/v1 (contrato em docs/openapi.yaml), pensado para falar com o edge_gateway.
 *
 * Toda escrita sai com Idempotency-Key (UUIDv4, ou a informada para reenvios), X-Timestamp, X-Signature e
 * traceparent W3C (o informado é propagado; senão um trace novo). O corpo é serializado uma única vez e
 * enviado exatamente como foi assinado. Use só no servidor: o segredo de assinatura não pode ir para o cliente final.
 */
final readonly class LedgerEdgeClient
{
    private const string USER_AGENT = 'fastlaravel-ledger-sdk-php/1.0';

    /**
     * @param  Closure(): int|null  $clock  segundos Unix (padrão time()); útil em testes
     */
    public function __construct(
        private Factory $http,
        private string $baseUrl,
        #[\SensitiveParameter]
        private string $token,
        #[\SensitiveParameter]
        private string $signingSecret,
        private float $timeoutSeconds = 10.0,
        private ?Closure $clock = null,
    ) {
        if ($signingSecret === '') {
            throw new InvalidArgumentException('signingSecret vazio: o servidor recusaria toda escrita com 401.');
        }
    }

    public function getWallet(?string $traceparent = null): Wallet
    {
        $response = $this->send('GET', '/api/v1/wallet', null, null, $traceparent);

        return Wallet::fromArray($this->data($response));
    }

    public function listEntries(?EntryType $type = null, ?string $cursor = null, ?string $traceparent = null): LedgerEntryPage
    {
        $query = array_filter(['type' => $type?->value, 'cursor' => $cursor], static fn (?string $v): bool => $v !== null);
        $path = '/api/v1/wallet/entries'.($query === [] ? '' : '?'.http_build_query($query));

        return LedgerEntryPage::fromArray($this->body($this->send('GET', $path, null, null, $traceparent)));
    }

    /**
     * @return WriteResult<Transfer>
     */
    public function transfer(TransferInput $input, ?string $idempotencyKey = null, ?string $traceparent = null): WriteResult
    {
        $key = $idempotencyKey ?? self::uuidV4();
        $response = $this->send('POST', '/api/v1/transfers', $input->toPayload(), $key, $traceparent);

        return new WriteResult(Transfer::fromArray($this->data($response)), $response->status() === 200, $key, self::traceId($response));
    }

    /**
     * @return WriteResult<Refund>
     */
    public function refundTransfer(string $referenceId, ?string $idempotencyKey = null, ?string $traceparent = null): WriteResult
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $referenceId) !== 1) {
            throw new InvalidArgumentException('referenceId deve ser um UUID.');
        }
        $key = $idempotencyKey ?? self::uuidV4();
        $response = $this->send('POST', "/api/v1/transfers/{$referenceId}/refund", [], $key, $traceparent);

        return new WriteResult(Refund::fromArray($this->data($response)), $response->status() === 200, $key, self::traceId($response));
    }

    /**
     * Agenda uma transferência (201). Saldo e limites só são verificados quando o agendamento vence.
     */
    public function scheduleTransfer(ScheduledTransferInput $input, ?string $traceparent = null): ScheduledTransfer
    {
        $response = $this->send('POST', '/api/v1/transfers/scheduled', $input->toPayload(), self::uuidV4(), $traceparent);

        return ScheduledTransfer::fromArray($this->data($response));
    }

    public function listScheduledTransfers(?string $cursor = null, ?string $traceparent = null): ScheduledTransferPage
    {
        $path = '/api/v1/transfers/scheduled'.($cursor === null ? '' : '?'.http_build_query(['cursor' => $cursor]));

        return ScheduledTransferPage::fromArray($this->body($this->send('GET', $path, null, null, $traceparent)));
    }

    /**
     * DELETE assinado sobre "{}". Já cancelado volta inalterado; concluído → ConflictException.
     */
    public function cancelScheduledTransfer(string $scheduleId, ?string $traceparent = null): ScheduledTransfer
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $scheduleId) !== 1) {
            throw new InvalidArgumentException('scheduleId deve ser um UUID.');
        }
        $response = $this->send('DELETE', "/api/v1/transfers/scheduled/{$scheduleId}", [], self::uuidV4(), $traceparent);

        return ScheduledTransfer::fromArray($this->data($response));
    }

    /**
     * @return WriteResult<Withdrawal>
     */
    public function requestWithdrawal(WithdrawalInput $input, ?string $idempotencyKey = null, ?string $traceparent = null): WriteResult
    {
        $key = $idempotencyKey ?? self::uuidV4();
        $response = $this->send('POST', '/api/v1/withdrawals', $input->toPayload(), $key, $traceparent);

        return new WriteResult(Withdrawal::fromArray($this->data($response)), $response->status() === 200, $key, self::traceId($response));
    }

    /**
     * Abre a carteira na moeda (BRL, USD ou EUR); se o usuário já a tem, devolve a existente com replayed = true.
     *
     * @return WriteResult<Wallet>
     */
    public function createWallet(string $currency, ?string $idempotencyKey = null, ?string $traceparent = null): WriteResult
    {
        $key = $idempotencyKey ?? self::uuidV4();
        $response = $this->send('POST', '/api/v1/wallets', ['currency' => $currency], $key, $traceparent);

        return new WriteResult(Wallet::fromArray($this->data($response)), $response->status() === 200, $key, self::traceId($response));
    }

    /**
     * @return WriteResult<Exchange>
     */
    public function exchangeCurrency(ExchangeInput $input, ?string $idempotencyKey = null, ?string $traceparent = null): WriteResult
    {
        $key = $idempotencyKey ?? self::uuidV4();
        $response = $this->send('POST', '/api/v1/wallets/exchange', $input->toPayload(), $key, $traceparent);

        return new WriteResult(Exchange::fromArray($this->data($response)), $response->status() === 200, $key, self::traceId($response));
    }

    /**
     * PUT assinado. Redução vale na hora; aumento volta em pending* até effectiveAt (carência de 24h).
     */
    public function updateLimits(LimitsInput $input, ?string $traceparent = null): AccountLimits
    {
        $response = $this->send('PUT', '/api/v1/wallet/limits', $input->toPayload(), self::uuidV4(), $traceparent);

        return AccountLimits::fromArray($this->data($response));
    }

    /**
     * Administrativo (token de usuário com is_admin): divide a carteira em até $shards sub-carteiras.
     * 200 (replayed = true) quando ela já tinha os shards pedidos.
     *
     * @return WriteResult<WalletShards>
     */
    public function shardWallet(int $walletId, int $shards = 8, ?string $idempotencyKey = null, ?string $traceparent = null): WriteResult
    {
        if ($walletId < 1 || $shards < 1) {
            throw new InvalidArgumentException('walletId e shards devem ser >= 1.');
        }
        $key = $idempotencyKey ?? self::uuidV4();
        $response = $this->send('POST', "/api/v1/ops/wallets/{$walletId}/shard", ['shards' => $shards], $key, $traceparent);

        return new WriteResult(WalletShards::fromArray($this->data($response)), $response->status() === 200, $key, self::traceId($response));
    }

    /**
     * 503 com corpo de saúde não é exceção: devolve OpsHealth com isDegraded() = true.
     */
    public function getOpsHealth(?string $traceparent = null): OpsHealth
    {
        $response = $this->send('GET', '/api/v1/ops/health', null, null, $traceparent, acceptDegraded: true);

        return OpsHealth::fromArray($this->data($response));
    }

    /**
     * `[]` nas escritas sem campos (estorno) vira o corpo "{}", assinado e enviado igual.
     *
     * @param  array<string, int|string>|null  $payload  null = sem corpo (GET)
     */
    private function send(
        string $method,
        string $pathAndQuery,
        ?array $payload,
        ?string $idempotencyKey,
        ?string $traceparent,
        bool $acceptDegraded = false,
    ): Response {
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$this->token,
            'User-Agent' => self::USER_AGENT,
            'traceparent' => $traceparent !== null && self::isTraceparent($traceparent) ? $traceparent : self::newTraceparent(),
        ];

        $request = $this->http->timeout($this->timeoutSeconds)->withoutRedirecting();

        try {
            if ($payload === null) {
                $response = $request->withHeaders($headers)->send($method, $this->url($pathAndQuery));
            } else {
                $response = $this->signed($request, $headers, $method, $pathAndQuery, $payload, (string) $idempotencyKey);
            }
        } catch (ConnectionException $e) {
            throw new TransportException($e->getMessage(), 0, previous: $e);
        }

        $status = $response->status();
        if (($status >= 200 && $status < 300) || ($acceptDegraded && $status === 503 && is_array($response->json('data')))) {
            return $response;
        }

        throw self::error($response);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, int|string>  $payload
     */
    private function signed(PendingRequest $request, array $headers, string $method, string $pathAndQuery, array $payload, string $key): Response
    {
        $body = json_encode($payload === [] ? new \stdClass : $payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = $this->clock !== null ? ($this->clock)() : time();
        // A assinatura cobre o path sem a query string, como getPathInfo() no servidor.
        $signedPath = (string) parse_url($this->url($pathAndQuery), PHP_URL_PATH);

        return $request
            ->withHeaders([
                ...$headers,
                'Idempotency-Key' => $key,
                'X-Timestamp' => (string) $timestamp,
                'X-Signature' => PayloadSigner::sign($this->signingSecret, $timestamp, $method, $signedPath, $body),
            ])
            ->withBody($body, 'application/json')
            ->send($method, $this->url($pathAndQuery));
    }

    private function url(string $pathAndQuery): string
    {
        return rtrim($this->baseUrl, '/').$pathAndQuery;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Response $response): array
    {
        $body = $response->json();
        if (! is_array($body)) {
            throw new UnexpectedResponseException('Resposta sem corpo JSON.', $response->status(), traceId: self::traceId($response));
        }

        /** @var array<string, mixed> $body */
        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function data(Response $response): array
    {
        $data = $this->body($response)['data'] ?? null;
        if (! is_array($data)) {
            throw new UnexpectedResponseException('Resposta sem "data".', $response->status(), traceId: self::traceId($response));
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    private static function error(Response $response): LedgerEdgeException
    {
        $status = $response->status();
        $json = $response->json();
        $json = is_array($json) ? $json : [];
        $message = is_string($json['message'] ?? null) ? $json['message'] : "HTTP {$status}";
        $errors = [];
        foreach (is_array($json['errors'] ?? null) ? $json['errors'] : [] as $field => $messages) {
            if (is_string($field) && is_array($messages)) {
                $errors[$field] = array_values(array_filter($messages, is_string(...)));
            }
        }
        $traceId = self::traceId($response);
        $requestId = $response->header('X-Request-Id') ?: null;
        $retryAfter = ctype_digit($response->header('Retry-After')) ? (int) $response->header('Retry-After') : null;

        return match ($status) {
            401 => new AuthenticationException($message, $status, $errors, $traceId, $requestId),
            409 => new ConflictException($message, $status, $errors, $traceId, $requestId),
            422 => new ValidationException($message, $status, $errors, $traceId, $requestId),
            429 => new RateLimitException($message, $status, $retryAfter, $errors, $traceId, $requestId),
            503 => new ServiceUnavailableException($message, $status, $retryAfter, $errors, $traceId, $requestId),
            default => new LedgerEdgeException($message, $status, $errors, $traceId, $requestId),
        };
    }

    private static function traceId(Response $response): ?string
    {
        return $response->header('X-Trace-Id') ?: null;
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function newTraceparent(): string
    {
        return '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01';
    }

    private static function isTraceparent(string $value): bool
    {
        return preg_match('/^[0-9a-f]{2}-(?!0{32})[0-9a-f]{32}-(?!0{16})[0-9a-f]{16}-[0-9a-f]{2}$/', $value) === 1;
    }
}
