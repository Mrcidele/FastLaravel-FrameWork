<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\User\StoreUserRequest;
use App\Http\Resources\User\UserResource;
use App\Services\User\CreateUserService;
use Illuminate\Http\JsonResponse;

final readonly class UserController
{
    public function store(StoreUserRequest $request, CreateUserService $service): JsonResponse
    {
        $user = $service->execute($request->toDto());

        return UserResource::make($user)->response()->setStatusCode(201);
    }
}
