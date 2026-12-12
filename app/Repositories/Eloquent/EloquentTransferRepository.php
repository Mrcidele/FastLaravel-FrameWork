<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\Finance\PaymentStatus;
use App\Models\Transfer;
use App\Repositories\Contracts\TransferRepositoryInterface;

final readonly class EloquentTransferRepository implements TransferRepositoryInterface
{
    public function __construct(
        private Transfer $model,
    ) {}

    public function create(
        string $referenceId,
        int $fromWalletId,
        int $toWalletId,
        int $amountCents,
        string $currency,
        PaymentStatus $status,
    ): Transfer {
        return $this->model->newQuery()->create([
            'reference_id' => $referenceId,
            'from_wallet_id' => $fromWalletId,
            'to_wallet_id' => $toWalletId,
            'amount_cents' => $amountCents,
            'currency' => $currency,
            'status' => $status,
        ]);
    }

    public function findByReferenceIdForUpdate(string $referenceId): ?Transfer
    {
        return $this->model->newQuery()
            ->with('fromWallet')
            ->where('reference_id', $referenceId)
            ->lockForUpdate()
            ->first();
    }

    public function markAsRefunded(Transfer $transfer, string $refundReferenceId): Transfer
    {
        $transfer->status = PaymentStatus::REFUNDED;
        $transfer->refund_reference_id = $refundReferenceId;
        $transfer->refunded_at = $transfer->freshTimestamp()->toImmutable();
        $transfer->save();

        return $transfer;
    }
}
