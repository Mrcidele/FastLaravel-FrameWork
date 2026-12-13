<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Finance\WithdrawalRequest;
use App\Http\Resources\Finance\WithdrawalResource;
use App\Services\Finance\RequestWithdrawalService;
use Illuminate\Http\JsonResponse;

final readonly class WithdrawalController
{
    public function store(WithdrawalRequest $request, RequestWithdrawalService $service): JsonResponse
    {
        $result = $service->execute($request->toDto());

        return WithdrawalResource::make($result)->response()->setStatusCode($result->replayed ? 200 : 201);
    }
}
