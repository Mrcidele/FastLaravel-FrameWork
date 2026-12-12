<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\Finance\PaymentStatus;
use App\Models\Transfer;

interface TransferRepositoryInterface
{
    public function create(
        string $referenceId,
        int $fromWalletId,
        int $toWalletId,
        int $amountCents,
        string $currency,
        PaymentStatus $status,
    ): Transfer;

    /**
     * Trava a linha da transferência (deve rodar dentro de transação) e carrega fromWallet.
     */
    public function findByReferenceIdForUpdate(string $referenceId): ?Transfer;

    public function markAsRefunded(Transfer $transfer, string $refundReferenceId): Transfer;
}
