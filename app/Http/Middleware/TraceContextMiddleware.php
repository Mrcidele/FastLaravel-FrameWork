<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Log\LogManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Correlaciona os logs com o trace W3C aberto pelo rust/edge_gateway (ou gera um, se ausente/inválido).
 */
final readonly class TraceContextMiddleware
{
    /** Atributo da requisição com o trace-id (lido pelo AdminAuditMiddleware). */
    public const string TRACE_ID_ATTRIBUTE = 'trace_id';

    private const string TRACEPARENT = '/^([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})(-.*)?$/';

    public function __construct(
        private LogManager $log,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $traceId = self::traceIdFrom($request->header('traceparent')) ?? bin2hex(random_bytes(16));

        // Sobrescrito a cada requisição: no Octane o LogManager é compartilhado entre elas.
        $this->log->shareContext(['trace_id' => $traceId]);
        $request->attributes->set(self::TRACE_ID_ATTRIBUTE, $traceId);

        $response = $next($request);
        $response->headers->set('X-Trace-Id', $traceId);

        return $response;
    }

    public static function traceIdFrom(?string $traceparent): ?string
    {
        if ($traceparent === null || preg_match(self::TRACEPARENT, $traceparent, $m) !== 1) {
            return null;
        }

        [, $version, $traceId, $parentId] = $m;
        $hasSuffix = ($m[5] ?? '') !== '';

        if ($version === 'ff' || ($version === '00' && $hasSuffix)) {
            return null;
        }

        if ($traceId === str_repeat('0', 32) || $parentId === str_repeat('0', 16)) {
            return null;
        }

        return $traceId;
    }
}
