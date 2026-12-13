<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Repositories\Contracts\ApiClientRepositoryInterface;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use SodiumException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anti-tampering e anti-replay das rotas financeiras de escrita, sobre a mensagem
 * "{X-Timestamp}.{MÉTODO}.{path}.{corpo bruto}":
 * - sem X-Client-Id: X-Signature = hex(hash_hmac('sha256', mensagem, segredo do assinante));
 * - com X-Client-Id (UUID de api_clients ativo): X-Signature = hex da assinatura Ed25519 destacada (64 bytes),
 *   verificada com a chave pública do parceiro. Sem fallback para HMAC.
 *
 * O parâmetro escolhe o segredo: "api" (padrão, clientes) ou "deposits" (provedor de pagamentos). Segredos
 * separados impedem que quem assina requisições de cliente consiga forjar um depósito. Ed25519 vale só no
 * perfil "api": api_clients não tem escopo, então um parceiro não pode assinar depósitos.
 */
final readonly class VerifyPayloadSignatureMiddleware
{
    public const int TOLERANCE_SECONDS = 60;

    /** Assinante → chave de configuração do segredo. */
    public const array SECRETS = [
        'api' => 'finance.api_signing_secret',
        'deposits' => 'finance.deposit_webhook_secret',
    ];

    public function __construct(
        private Config $config,
        private LoggerInterface $logger,
        private ApiClientRepositoryInterface $apiClients,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $signer = 'api'): Response
    {
        if ($request->headers->has('X-Client-Id')) {
            return $signer === 'api' && $this->verifiesEd25519($request) ? $next($request) : self::reject();
        }

        $secret = isset(self::SECRETS[$signer]) ? $this->config->get(self::SECRETS[$signer]) : null;
        if (! is_string($secret) || $secret === '') {
            // Falha fechada: sem segredo, qualquer assinatura seria forjável.
            $this->logger->error('Segredo de assinatura não configurado; requisições assinadas são recusadas.', ['signer' => $signer]);

            return self::reject();
        }

        [$timestamp, $signature] = self::signatureHeaders($request);
        if ($timestamp === null || $signature === null) {
            return self::reject();
        }

        $expected = self::sign($secret, $timestamp, $request->getMethod(), $request->getPathInfo(), $request->getContent());

        if (! hash_equals($expected, strtolower($signature))) {
            return self::reject();
        }

        return $next($request);
    }

    public static function sign(#[\SensitiveParameter] string $secret, string $timestamp, string $method, string $path, string $body): string
    {
        return hash_hmac('sha256', self::message($timestamp, $method, $path, $body), $secret);
    }

    public static function message(string $timestamp, string $method, string $path, string $body): string
    {
        return "{$timestamp}.{$method}.{$path}.{$body}";
    }

    private function verifiesEd25519(Request $request): bool
    {
        $clientId = $request->header('X-Client-Id');
        [$timestamp, $signature] = self::signatureHeaders($request);

        // UUID validado antes da query: no PostgreSQL um valor inválido numa coluna uuid seria erro de SQL.
        if (! is_string($clientId) || ! Str::isUuid($clientId) || $timestamp === null || $signature === null
            || preg_match('/^[0-9a-f]{128}$/i', $signature) !== 1) {
            return false;
        }

        // Cliente inexistente ou inativo recebe a mesma resposta de assinatura inválida (sem enumeração).
        $publicKeyHex = $this->apiClients->findActivePublicKeyHex(strtolower($clientId));
        if ($publicKeyHex === null || preg_match('/^[0-9a-f]{64}$/i', $publicKeyHex) !== 1) {
            return false;
        }

        $signatureBytes = hex2bin($signature);
        $publicKey = hex2bin($publicKeyHex);
        if ($signatureBytes === false || $signatureBytes === '' || $publicKey === false || $publicKey === '') {
            return false;
        }

        $message = self::message($timestamp, $request->getMethod(), $request->getPathInfo(), $request->getContent());

        try {
            return sodium_crypto_sign_verify_detached($signatureBytes, $message, $publicKey);
        } catch (SodiumException) {
            return false;
        }
    }

    /**
     * X-Timestamp (Unix, dentro da janela) e X-Signature; [null, null] se ausentes, malformados ou expirados.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function signatureHeaders(Request $request): array
    {
        $timestamp = $request->header('X-Timestamp');
        $signature = $request->header('X-Signature');

        if (! is_string($timestamp) || ! is_string($signature) || preg_match('/^\d{1,12}$/', $timestamp) !== 1
            || abs(CarbonImmutable::now()->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return [null, null];
        }

        return [$timestamp, $signature];
    }

    private static function reject(): JsonResponse
    {
        // Mesma resposta para ausente, expirada ou inválida: não serve de oráculo.
        return new JsonResponse(
            ['message' => 'Assinatura da requisição ausente, expirada ou inválida.'],
            JsonResponse::HTTP_UNAUTHORIZED,
        );
    }
}
