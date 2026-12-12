<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Finance\RefundTransferRequest;
use App\Http\Requests\Finance\TransferFundsRequest;
use App\Http\Resources\Finance\RefundResource;
use App\Http\Resources\Finance\TransferResource;
use App\Services\Finance\RefundTransferService;
use App\Services\Finance\TransferFundsService;
use Illuminate\Http\JsonResponse;

final readonly class TransferController
{
    public function store(TransferFundsRequest $request, TransferFundsService $service): JsonResponse
    {
        $result = $service->execute($request->toDto());

        // Repetição com a mesma Idempotency-Key devolve o resultado original com 200.
        return TransferResource::make($result)->response()->setStatusCode($result->replayed ? 200 : 201);
    }

    /**
     * O referenceId da rota é validado e lido pelo RefundTransferRequest (toDto()).
     */
    public function refund(RefundTransferRequest $request, RefundTransferService $service): JsonResponse
    {
        $result = $service->execute($request->toDto());

        return RefundResource::make($result)->response()->setStatusCode($result->replayed ? 200 : 201);
    }
}
