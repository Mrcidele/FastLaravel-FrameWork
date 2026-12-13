<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use Carbon\CarbonImmutable;

/**
 * Consultas do TransactionPolicyGuardService sobre o Ledger (rodam dentro da transação, com a carteira travada).
 */
interface TransactionPolicyRepositoryInterface
{
    /**
     * Soma dos lançamentos DEBIT da carteira com created_at >= $since.
     */
    public function sumDebitsSince(int $walletId, CarbonImmutable $since): int;

    /**
     * Transferências da carteira para o usuário, com esse valor, a partir de $since.
     */
    public function countRecentTransfers(int $fromWalletId, int $toUserId, int $amountCents, CarbonImmutable $since): int;

    /**
     * Saques da carteira para esse destino, com esse valor, a partir de $since.
     */
    public function countRecentWithdrawals(int $walletId, string $destination, int $amountCents, CarbonImmutable $since): int;
}
