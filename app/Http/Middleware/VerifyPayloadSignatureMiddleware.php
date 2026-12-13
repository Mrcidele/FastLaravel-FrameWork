<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Anti-tampering e anti-replay das rotas financeiras de escrita:
 * X-Signature = hex(hash_hmac('sha256', "{X-Timestamp}.{MÉTODO}.{path}.{corpo bruto}", segredo do assinante)).
 *
 * O parâmetro escolhe o segredo: "api" (padrão, clientes) ou "deposits" (provedor de pagamentos). Segredos
 * separados impedem que quem assina requisições de cliente consiga forjar um depósito.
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
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $signer = 'api'): Response
    {
        $secret = isset(self::SECRETS[$signer]) ? $this->config->get(self::SECRETS[$signer]) : null;
        if (! is_string($secret) || $secret === '') {
            // Falha fechada: sem segredo, qualquer assinatura seria forjável.
            $this->logger->error('Segredo de assinatura não configurado; requisições assinadas são recusadas.', ['signer' => $signer]);

            return self::reject();
        }

        $timestamp = $request->header('X-Timestamp');
        $signature = $request->header('X-Signature');

        if (! is_string($timestamp) || ! is_string($signature) || preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            return self::reject();
        }

        if (abs(CarbonImmutable::now()->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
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
        return hash_hmac('sha256', "{$timestamp}.{$method}.{$path}.{$body}", $secret);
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
