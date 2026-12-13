<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\RefundResultDTO;
use App\DTOs\Finance\RefundTransferDTO;
use App\DTOs\Finance\TransferWebhookPayloadDTO;
use App\Enums\Finance\EntryType;
use App\Enums\Finance\PaymentStatus;
use App\Enums\Finance\WebhookEvent;
use App\Exceptions\Finance\IdempotencyKeyConflictException;
use App\Exceptions\Finance\InsufficientFundsException;
use App\Exceptions\Finance\InvalidTransferStateException;
use App\Exceptions\Finance\WalletNotFoundException;
use App\Models\Transfer;
use App\Repositories\Contracts\OutboxWebhookRepositoryInterface;
use App\Repositories\Contracts\TransferRepositoryInterface;
use App\Repositories\Contracts\WalletRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class RefundTransferService
{
    public function __construct(
        private TransferRepositoryInterface $transferRepository,
        private WalletRepositoryInterface $walletRepository,
        private OutboxWebhookRepositoryInterface $outboxRepository,
    ) {}

    public function execute(RefundTransferDTO $dto): RefundResultDTO
    {
        try {
            return DB::transaction(fn (): RefundResultDTO => $this->refund($dto), attempts: 3);
        } catch (UniqueConstraintViolationException) {
            // A linha da transferência serializa estornos dela mesma; colisão aqui é a mesma chave
            // sendo usada ao mesmo tempo para estornar outra transferência.
            throw new IdempotencyKeyConflictException('Idempotency-Key já utilizada com outros dados.');
        }
    }

    private function refund(RefundTransferDTO $dto): RefundResultDTO
    {
        $transfer = $this->transferRepository->findByReferenceIdForUpdate($dto->referenceId)
            ?? throw (new ModelNotFoundException)->setModel(Transfer::class, [$dto->referenceId]);

        if ($transfer->fromWallet?->user_id !== $dto->actorUserId) {
            throw new AuthorizationException('Apenas o remetente pode estornar esta transferência.');
        }

        $replay = $this->findExistingRefund($transfer, $dto);
        if ($replay !== null) {
            return $replay;
        }

        if (! $transfer->status->canTransitionTo(PaymentStatus::REFUNDED)) {
            throw new InvalidTransferStateException(
                "Transferência com status '{$transfer->status->value}' não pode ser estornada.",
            );
        }

        // Exatamente as carteiras da transferência (o crédito pode ter caído num shard do destinatário),
        // na ordem global de travamento (user_id, id).
        $wallets = $this->walletRepository->lockInOrder([$transfer->from_wallet_id, $transfer->to_wallet_id]);

        $sender = $wallets[$transfer->from_wallet_id] ?? throw new WalletNotFoundException('Carteira de origem não encontrada.');
        $recipient = $wallets[$transfer->to_wallet_id] ?? throw new WalletNotFoundException('Carteira de destino não encontrada.');

        if ($recipient->balance_cents < $transfer->amount_cents) {
            throw new InsufficientFundsException('Saldo insuficiente na carteira de destino para o estorno.');
        }

        $refundReferenceId = (string) Str::uuid7();
        $description = "Estorno da transferência {$transfer->reference_id}";

        $debit = $this->walletRepository->appendLedgerEntry(
            $recipient, EntryType::DEBIT, $transfer->amount_cents, $refundReferenceId, self::debitKey($dto), $description,
        );
        $credit = $this->walletRepository->appendLedgerEntry(
            $sender, EntryType::CREDIT, $transfer->amount_cents, $refundReferenceId, self::creditKey($dto), $description,
        );

        $transfer = $this->transferRepository->markAsRefunded($transfer, $refundReferenceId);

        $now = CarbonImmutable::now();
        $this->outboxRepository->enqueue(WebhookEvent::TRANSFER_REFUNDED, new TransferWebhookPayloadDTO(
            referenceId: $transfer->reference_id,
            fromUserId: $sender->user_id,
            toUserId: $recipient->user_id,
            amountCents: $transfer->amount_cents,
            currency: $transfer->currency,
            status: PaymentStatus::REFUNDED,
            occurredAt: ($transfer->refunded_at ?? $now)->toIso8601String(),
            refundReferenceId: $refundReferenceId,
        ), $now);

        return new RefundResultDTO($transfer, $refundReferenceId, $debit, $credit, replayed: false);
    }

    private function findExistingRefund(Transfer $transfer, RefundTransferDTO $dto): ?RefundResultDTO
    {
        $debit = $this->walletRepository->findLedgerEntryByIdempotencyKey(self::debitKey($dto));
        if ($debit === null) {
            return null;
        }

        $credit = $this->walletRepository->findLedgerEntryByIdempotencyKey(self::creditKey($dto));

        if ($credit === null || $transfer->refund_reference_id !== $debit->reference_id) {
            throw new IdempotencyKeyConflictException('Idempotency-Key já utilizada com outros dados.');
        }

        return new RefundResultDTO($transfer, $debit->reference_id, $debit, $credit, replayed: true);
    }

    private static function debitKey(RefundTransferDTO $dto): string
    {
        return $dto->idempotencyKey.':refund_debit';
    }

    private static function creditKey(RefundTransferDTO $dto): string
    {
        return $dto->idempotencyKey.':refund_credit';
    }
}
