<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Rotas administrativas de operação: exige usuário autenticado com users.is_admin (depois do auth:sanctum).
 */
final readonly class EnsureUserIsAdminMiddleware
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->is_admin) {
            throw new AccessDeniedHttpException('Acesso restrito a administradores.');
        }

        return $next($request);
    }
}
