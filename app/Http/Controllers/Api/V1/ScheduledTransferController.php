<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Finance\CancelScheduledTransferRequest;
use App\Http\Requests\Finance\CreateScheduledTransferRequest;
use App\Http\Requests\Finance\ListScheduledTransfersRequest;
use App\Http\Resources\Finance\ScheduledTransferResource;
use App\Services\Finance\CancelScheduledTransferService;
use App\Services\Finance\CreateScheduledTransferService;
use App\Services\Finance\ScheduledTransferQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final readonly class ScheduledTransferController
{
    public function store(CreateScheduledTransferRequest $request, CreateScheduledTransferService $service): JsonResponse
    {
        return ScheduledTransferResource::make($service->execute($request->toDto()))->response()->setStatusCode(201);
    }

    public function index(ListScheduledTransfersRequest $request, ScheduledTransferQueryService $service): AnonymousResourceCollection
    {
        return ScheduledTransferResource::collection($service->listForUser($request->toDto()));
    }

    public function destroy(CancelScheduledTransferRequest $request, CancelScheduledTransferService $service): ScheduledTransferResource
    {
        return ScheduledTransferResource::make($service->execute($request->toDto()));
    }
}
