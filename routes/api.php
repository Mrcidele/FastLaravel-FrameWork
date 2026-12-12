<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\TransferController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/users', [UserController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('api.v1.users.store');

    Route::post('/transfers', [TransferController::class, 'store'])
        ->middleware(['auth:sanctum', 'throttle:30,1'])
        ->name('api.v1.transfers.store');

    Route::post('/transfers/{referenceId}/refund', [TransferController::class, 'refund'])
        ->whereUuid('referenceId')
        ->middleware(['auth:sanctum', 'throttle:20,1'])
        ->name('api.v1.transfers.refund');
});
