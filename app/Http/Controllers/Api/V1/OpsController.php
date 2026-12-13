<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Ops\ShardWalletRequest;
use App\Http\Resources\Ops\OpsHealthResource;
use App\Http\Resources\Ops\WalletShardsResource;
use App\Services\Ops\OpsHealthService;
use App\Services\Ops\ShardWalletService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class OpsController
{
    private const string OPENAPI_PATH = 'docs/openapi.yaml';

    public function __construct(
        private Application $app,
    ) {}

    public function health(OpsHealthService $service): JsonResponse
    {
        $health = $service->check();

        return OpsHealthResource::make($health)->response()->setStatusCode($health->isHealthy() ? 200 : 503);
    }

    public function shardWallet(ShardWalletRequest $request, ShardWalletService $service): JsonResponse
    {
        $result = $service->execute($request->toDto());

        return WalletShardsResource::make($result)->response()->setStatusCode($result->createdCount > 0 ? 201 : 200);
    }

    /**
     * Pública fora de produção; em produção exige token Sanctum.
     */
    public function openApi(Request $request): Response
    {
        if ($this->app->isProduction() && $request->user('sanctum') === null) {
            throw new AuthenticationException;
        }

        $path = $this->app->basePath(self::OPENAPI_PATH);
        $spec = is_file($path) ? file_get_contents($path) : false;
        if ($spec === false) {
            throw new NotFoundHttpException;
        }

        return new Response($spec, 200, [
            'Content-Type' => 'application/yaml; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
