<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\DTOs\Ops\AdminAuditEntryDTO;
use App\Models\User;
use App\Repositories\Contracts\AdminAuditLogRepositoryInterface;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Grava em admin_audit_logs toda requisição autenticada às rotas /api/v1/ops/* (inclusive 403, 422 e 429), depois
 * da resposta pronta. Fica logo após o auth:sanctum: 401 não é gravado (sem ator, seria só ruído).
 * Falha ao gravar não derruba a resposta (o /ops/health precisa responder com o banco fora): log critical.
 */
final readonly class AdminAuditMiddleware
{
    public function __construct(
        private AdminAuditLogRepositoryInterface $auditLogs,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $route = $request->route();
        $method = $request->getMethod();
        $path = mb_substr($request->getPathInfo(), 0, 255);
        $action = $route instanceof Route && $route->getName() !== null ? $route->getName() : "{$method} {$path}";
        $user = $request->user();
        $traceId = $request->attributes->get(TraceContextMiddleware::TRACE_ID_ATTRIBUTE);

        try {
            $this->auditLogs->record(new AdminAuditEntryDTO(
                actorUserId: $user instanceof User ? $user->id : null,
                action: mb_substr($action, 0, 100),
                method: $method,
                path: $path,
                ipAddress: $request->ip(),
                traceId: is_string($traceId) ? $traceId : null,
                payloadHash: hash('sha256', $request->getContent()),
                statusCode: $response->getStatusCode(),
            ));
        } catch (Throwable $e) {
            $this->logger->critical('Falha ao gravar o audit log administrativo.', [
                'action' => $action,
                'exception' => $e::class,
            ]);
        }

        return $response;
    }
}
