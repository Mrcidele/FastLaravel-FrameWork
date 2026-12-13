<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Finance\AccountLimitsDTO;
use App\Models\AccountLimit;
use App\Repositories\Contracts\AccountLimitRepositoryInterface;

final readonly class EloquentAccountLimitRepository implements AccountLimitRepositoryInterface
{
    public function __construct(
        private AccountLimit $model,
    ) {}

    public function firstOrCreateForUser(int $userId): AccountLimit
    {
        // createOrFirst: uma corrida na constraint unique(user_id) devolve a existente.
        return $this->model->newQuery()->firstOrCreate(['user_id' => $userId]);
    }

    public function findByUserId(int $userId): ?AccountLimit
    {
        return $this->model->newQuery()->where('user_id', $userId)->first();
    }

    public function findByUserIdForUpdate(int $userId): ?AccountLimit
    {
        return $this->model->newQuery()->where('user_id', $userId)->lockForUpdate()->first();
    }

    public function apply(AccountLimit $limit, AccountLimitsDTO $limits): AccountLimit
    {
        $limit->daily_limit_cents = $limits->dailyLimitCents;
        $limit->nightly_limit_cents = $limits->nightlyLimitCents;
        $limit->single_tx_limit_cents = $limits->singleTxLimitCents;
        $limit->pending_daily_limit_cents = $limits->pendingDailyLimitCents;
        $limit->pending_nightly_limit_cents = $limits->pendingNightlyLimitCents;
        $limit->pending_single_tx_limit_cents = $limits->pendingSingleTxLimitCents;
        $limit->effective_at = $limits->effectiveAt;
        $limit->save();

        return $limit;
    }
}
