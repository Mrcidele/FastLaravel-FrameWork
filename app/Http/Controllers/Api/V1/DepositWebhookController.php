<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Finance\ProcessDepositRequest;
use App\Http\Resources\Finance\DepositResource;
use App\Services\Finance\ProcessDepositService;
use Illuminate\Http\JsonResponse;

final readonly class DepositWebhookController
{
    public function store(ProcessDepositRequest $request, ProcessDepositService $service): JsonResponse
    {
        $result = $service->execute($request->toDto());

        // Reentrega do mesmo external_transaction_id devolve o crédito original com 200.
        return DepositResource::make($result)->response()->setStatusCode($result->replayed ? 200 : 201);
    }
}
