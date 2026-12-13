<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\DepositWebhookController;
use App\Http\Controllers\Api\V1\OpsController;
use App\Http\Controllers\Api\V1\ScheduledTransferController;
use App\Http\Controllers\Api\V1\TransferController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\Api\V1\WithdrawalController;
use App\Http\Middleware\AdminAuditMiddleware;
use App\Http\Middleware\EnsureUserIsAdminMiddleware;
use App\Http\Middleware\VerifyPayloadSignatureMiddleware;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/users', [UserController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('api.v1.users.store');

    Route::post('/transfers', [TransferController::class, 'store'])
        ->middleware([VerifyPayloadSignatureMiddleware::class, 'auth:sanctum', 'throttle:30,1'])
        ->name('api.v1.transfers.store');

    // Agendadas: executadas por finance:process-scheduled; o prefixo "scheduled" separa o contador por usuário.
    Route::post('/transfers/scheduled', [ScheduledTransferController::class, 'store'])
        ->middleware([VerifyPayloadSignatureMiddleware::class, 'auth:sanctum', 'throttle:20,1,scheduled'])
        ->name('api.v1.transfers.scheduled.store');

    Route::get('/transfers/scheduled', [ScheduledTransferController::class, 'index'])
        ->middleware(['auth:sanctum', 'throttle:60,1,scheduled-list'])
        ->name('api.v1.transfers.scheduled.index');

    Route::delete('/transfers/scheduled/{scheduleId}', [ScheduledTransferController::class, 'destroy'])
        ->whereUuid('scheduleId')
        ->middleware([VerifyPayloadSignatureMiddleware::class, 'auth:sanctum', 'throttle:20,1,scheduled'])
        ->name('api.v1.transfers.scheduled.destroy');

    Route::post('/transfers/{referenceId}/refund', [TransferController::class, 'refund'])
        ->whereUuid('referenceId')
        ->middleware([VerifyPayloadSignatureMiddleware::class, 'auth:sanctum', 'throttle:20,1'])
        ->name('api.v1.transfers.refund');

    // Cash-in: chamado pelo provedor de pagamentos, autenticado só pela assinatura com DEPOSIT_WEBHOOK_SECRET.
    Route::post('/webhooks/deposits', [DepositWebhookController::class, 'store'])
        ->middleware(VerifyPayloadSignatureMiddleware::class.':deposits')
        ->name('api.v1.webhooks.deposits');

    Route::post('/withdrawals', [WithdrawalController::class, 'store'])
        ->middleware([VerifyPayloadSignatureMiddleware::class, 'auth:sanctum', 'throttle:20,1,withdrawal'])
        ->name('api.v1.withdrawals.store');

    // Carteira adicional em outra moeda (idempotente por moeda: a existente volta com 200).
    Route::post('/wallets', [WalletController::class, 'store'])
        ->middleware(['auth:sanctum', 'throttle:10,1,wallets'])
        ->name('api.v1.wallets.store');

    Route::post('/wallets/exchange', [WalletController::class, 'exchange'])
        ->middleware([VerifyPayloadSignatureMiddleware::class, 'auth:sanctum', 'throttle:20,1,exchange'])
        ->name('api.v1.wallets.exchange');

    // Redução de limite vale na hora; aumento só após 24h.
    Route::put('/wallet/limits', [WalletController::class, 'updateLimits'])
        ->middleware([VerifyPayloadSignatureMiddleware::class, 'auth:sanctum', 'throttle:10,1,limits'])
        ->name('api.v1.wallet.limits.update');

    // Prefixo "wallet": sem ele o contador por usuário seria o mesmo das rotas de transferência.
    Route::middleware(['auth:sanctum', 'throttle:60,1,wallet'])->group(function (): void {
        Route::get('/wallet', [WalletController::class, 'show'])->name('api.v1.wallet.show');
        Route::get('/wallet/entries', [WalletController::class, 'entries'])->name('api.v1.wallet.entries');
    });

    // Toda rota /ops/* passa pelo AdminAuditMiddleware logo após a autenticação (admin_audit_logs, imutável).
    Route::prefix('ops')->middleware(['auth:sanctum', AdminAuditMiddleware::class])->group(function (): void {
        Route::get('/health', [OpsController::class, 'health'])
            ->middleware('throttle:60,1,ops')
            ->name('api.v1.ops.health');

        // Administrativa: divide uma hot-wallet em sub-carteiras que recebem os créditos.
        Route::post('/wallets/{walletId}/shard', [OpsController::class, 'shardWallet'])
            ->whereNumber('walletId')
            ->middleware([EnsureUserIsAdminMiddleware::class, 'throttle:10,1,ops-shard'])
            ->name('api.v1.ops.wallets.shard');
    });

    // Pública fora de produção; em produção o controller exige token Sanctum.
    Route::get('/docs/openapi.yaml', [OpsController::class, 'openApi'])->name('api.v1.docs.openapi');
});
