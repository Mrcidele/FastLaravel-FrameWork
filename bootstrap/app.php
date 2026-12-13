<?php

declare(strict_types=1);

use App\Exceptions\Finance\CurrencyMismatchException;
use App\Exceptions\Finance\IdempotencyKeyConflictException;
use App\Exceptions\Finance\InsufficientFundsException;
use App\Exceptions\Finance\InvalidExchangeException;
use App\Exceptions\Finance\InvalidRecipientKeyException;
use App\Exceptions\Finance\InvalidShardingException;
use App\Exceptions\Finance\InvalidTransferStateException;
use App\Exceptions\Finance\TransactionLimitExceededException;
use App\Exceptions\Finance\VelocityLimitExceededException;
use App\Exceptions\Finance\WalletNotFoundException;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Http\Middleware\TraceContextMiddleware;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Listeners são registrados explicitamente no AppServiceProvider; a descoberta automática os duplicaria.
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware): void {
        // Primeiro da pilha: o trace_id entra no contexto de log antes de qualquer outro middleware.
        $middleware->prepend(TraceContextMiddleware::class);
        $middleware->append(SecurityHeadersMiddleware::class);
        // rust/edge_gateway (loopback) sobrescreve X-Forwarded-For/Proto; sem isso o throttle por IP veria só 127.0.0.1.
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1'],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson(),
        );

        $exceptions->render(fn (LockTimeoutException $e): JsonResponse => new JsonResponse(
            ['message' => 'A requisição já está em processamento. Tente novamente em instantes.'],
            JsonResponse::HTTP_CONFLICT,
        ));

        $exceptions->render(fn (InsufficientFundsException|WalletNotFoundException|CurrencyMismatchException|InvalidRecipientKeyException|InvalidExchangeException|InvalidShardingException|TransactionLimitExceededException $e): JsonResponse => new JsonResponse(
            ['message' => $e->getMessage()],
            JsonResponse::HTTP_UNPROCESSABLE_ENTITY,
        ));

        $exceptions->render(fn (VelocityLimitExceededException $e): JsonResponse => new JsonResponse(
            ['message' => $e->getMessage()],
            JsonResponse::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $e->retryAfterSeconds],
        ));

        $exceptions->render(fn (IdempotencyKeyConflictException|InvalidTransferStateException $e): JsonResponse => new JsonResponse(
            ['message' => $e->getMessage()],
            JsonResponse::HTTP_CONFLICT,
        ));
    })->create();
