<?php

declare(strict_types=1);

namespace App\Console\Commands\Dev;

use App\Http\Middleware\VerifyPayloadSignatureMiddleware;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Str;

final class GenerateSignedCurlCommand extends Command
{
    /** @var string */
    protected $signature = 'dev:signed-curl
        {method : Método HTTP, ex.: POST}
        {path : Caminho, ex.: /api/v1/transfers}
        {jsonPayload? : Corpo JSON enviado e assinado exatamente como informado}
        {--token= : Token Sanctum (Authorization: Bearer)}
        {--url=http://127.0.0.1:8080 : Origem (padrão: edge_gateway local)}';

    /** @var string */
    protected $description = 'Imprime um curl com X-Timestamp, X-Signature e Idempotency-Key válidos (expira em 60s)';

    public function handle(Config $config): int
    {
        if ($this->laravel->environment('production')) {
            $this->components->error('dev:signed-curl não roda em produção.');

            return self::FAILURE;
        }

        $secret = $config->get('finance.api_signing_secret');
        if (! is_string($secret) || $secret === '') {
            $this->components->error('API_SIGNING_SECRET não configurado.');

            return self::FAILURE;
        }

        $method = strtoupper((string) $this->argument('method'));
        if (preg_match('/^[A-Z]{3,7}$/', $method) !== 1) {
            $this->components->error('Método HTTP inválido.');

            return self::INVALID;
        }

        $body = $this->argument('jsonPayload');
        $body = is_string($body) ? $body : '';
        if ($body !== '' && ! json_validate($body)) {
            $this->components->error('jsonPayload não é um JSON válido.');

            return self::INVALID;
        }

        $path = '/'.ltrim((string) $this->argument('path'), '/');
        // A assinatura cobre só o path (getPathInfo()), sem a query string.
        $signedPath = (string) parse_url($path, PHP_URL_PATH);
        $timestamp = (string) CarbonImmutable::now()->getTimestamp();
        $url = rtrim((string) $this->option('url'), '/').$path;

        $parts = [
            'curl -sS -X '.$method.' '.escapeshellarg($url),
            '-H '.escapeshellarg('Accept: application/json'),
            '-H '.escapeshellarg('Content-Type: application/json'),
            '-H '.escapeshellarg('Idempotency-Key: '.Str::uuid7()),
            '-H '.escapeshellarg('X-Timestamp: '.$timestamp),
            '-H '.escapeshellarg('X-Signature: '.VerifyPayloadSignatureMiddleware::sign($secret, $timestamp, $method, $signedPath, $body)),
        ];

        $token = $this->option('token');
        if (is_string($token) && $token !== '') {
            $parts[] = '-H '.escapeshellarg('Authorization: Bearer '.$token);
        }

        if ($body !== '') {
            $parts[] = '--data-raw '.escapeshellarg($body);
        }

        $this->line(implode(" \\\n  ", $parts));

        return self::SUCCESS;
    }
}
