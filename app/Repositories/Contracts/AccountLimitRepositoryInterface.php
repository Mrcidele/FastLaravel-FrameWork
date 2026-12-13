<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Finance\AccountLimitsDTO;
use App\Models\AccountLimit;

interface AccountLimitRepositoryInterface
{
    /**
     * Idempotente: devolve os limites do usuário ou cria com os valores padrão.
     */
    public function firstOrCreateForUser(int $userId): AccountLimit;

    public function findByUserId(int $userId): ?AccountLimit;

    public function findByUserIdForUpdate(int $userId): ?AccountLimit;

    /**
     * Grava o estado completo (vigentes, pendentes e effective_at).
     */
    public function apply(AccountLimit $limit, AccountLimitsDTO $limits): AccountLimit;
}
