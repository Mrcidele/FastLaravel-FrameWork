<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Finance\CreateWalletRequest;
use App\Http\Requests\Finance\ExchangeCurrencyRequest;
use App\Http\Requests\Finance\ListLedgerEntriesRequest;
use App\Http\Requests\Finance\UpdateAccountLimitsRequest;
use App\Http\Resources\Finance\AccountLimitsResource;
use App\Http\Resources\Finance\ExchangeResource;
use App\Http\Resources\Finance\LedgerEntryResource;
use App\Http\Resources\Finance\WalletResource;
use App\Services\Finance\CreateWalletService;
use App\Services\Finance\ExchangeCurrencyService;
use App\Services\Finance\UpdateAccountLimitsService;
use App\Services\Finance\WalletQueryService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Sem parâmetro de carteira na rota: o escopo é sempre o usuário autenticado (sem IDOR).
 */
final readonly class WalletController
{
    public function show(Request $request, WalletQueryService $service): WalletResource
    {
        $user = $request->user() ?? throw new AuthenticationException;

        return WalletResource::make($service->summaryForUser($user->id));
    }

    public function store(CreateWalletRequest $request, CreateWalletService $service): JsonResponse
    {
        $result = $service->execute($request->toDto());

        return WalletResource::make($result->wallet)->response()->setStatusCode($result->created ? 201 : 200);
    }

    public function exchange(ExchangeCurrencyRequest $request, ExchangeCurrencyService $service): JsonResponse
    {
        $result = $service->execute($request->toDto());

        return ExchangeResource::make($result)->response()->setStatusCode($result->replayed ? 200 : 201);
    }

    public function updateLimits(UpdateAccountLimitsRequest $request, UpdateAccountLimitsService $service): AccountLimitsResource
    {
        return AccountLimitsResource::make($service->execute($request->toDto()));
    }

    public function entries(ListLedgerEntriesRequest $request, WalletQueryService $service): AnonymousResourceCollection
    {
        $dto = $request->toDto();
        $entries = $service->listEntries($dto);

        if ($dto->type !== null) {
            $entries->appends('type', $dto->type->value);
        }

        return LedgerEntryResource::collection($entries);
    }
}
