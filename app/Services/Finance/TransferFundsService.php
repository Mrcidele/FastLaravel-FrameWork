<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\TransferDTO;
use App\DTOs\Finance\TransferResultDTO;
use App\DTOs\Finance\TransferWebhookPayloadDTO;
use App\Enums\Finance\EntryType;
use App\Enums\Finance\PaymentStatus;
use App\Enums\Finance\WebhookEvent;
use App\Exceptions\Finance\CurrencyMismatchException;
use App\Exceptions\Finance\IdempotencyKeyConflictException;
use App\Exceptions\Finance\InsufficientFundsException;
use App\Exceptions\Finance\InvalidRecipientKeyException;
use App\Exceptions\Finance\WalletNotFoundException;
use App\Repositories\Contracts\OutboxWebhookRepositoryInterface;
use App\Repositories\Contracts\TransferRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Contracts\WalletRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class TransferFundsService
{
    public function __construct(
        private WalletRepositoryInterface $walletRepository,
        private TransferRepositoryInterface $transferRepository,
        private OutboxWebhookRepositoryInterface $outboxRepository,
        private UserRepositoryInterface $userRepository,
        private TransactionPolicyGuardService $policyGuard,
    ) {}

    public function execute(TransferDTO $dto): TransferResultDTO
    {
        if ($dto->amountCents <= 0) {
            throw new InvalidArgumentException('O valor da transferência deve ser maior que zero.');
        }

        $toUserId = $this->resolveRecipientId($dto);

        if ($dto->fromUserId === $toUserId) {
            throw $dto->toKey === null
                ? new InvalidArgumentException('Origem e destino da transferência devem ser diferentes.')
                : new InvalidRecipientKeyException;
        }

        // Caminho rápido: requisição repetida não abre transação nem trava carteiras.
        $existing = $this->findExistingTransfer($dto, $toUserId);
        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($dto, $toUserId): TransferResultDTO {
                // Remetente: carteira principal. Destinatário: um shard sorteado, se a carteira tiver shards
                // (hot-wallet), para que créditos concorrentes não disputem a mesma linha.
                $wallets = $this->walletRepository->findTransferWalletsForUpdate($dto->fromUserId, $toUserId);

                // Rechecagem com as carteiras travadas: uma requisição concorrente com a mesma chave
                // pode ter concluído enquanto esta aguardava o lock.
                $existing = $this->findExistingTransfer($dto, $toUserId);
                if ($existing !== null) {
                    return $existing;
                }

                $from = $wallets['from'] ?? throw new WalletNotFoundException('Carteira de origem não encontrada.');
                // Por chave, "sem carteira" responde igual a "chave inexistente" (sem enumeração de contas).
                $to = $wallets['to'] ?? throw ($dto->toKey === null
                    ? new WalletNotFoundException('Carteira de destino não encontrada.')
                    : new InvalidRecipientKeyException);

                if ($from->currency !== $to->currency) {
                    throw new CurrencyMismatchException('As carteiras de origem e destino usam moedas diferentes.');
                }

                // Limites e velocity com a carteira de origem travada (replays já saíram acima).
                $this->policyGuard->assertTransferAllowed($from, $to->user_id, $dto->amountCents);

                if ($from->balance_cents < $dto->amountCents) {
                    throw new InsufficientFundsException('Saldo insuficiente para a transferência.');
                }

                $referenceId = (string) Str::uuid7();

                $debit = $this->walletRepository->appendLedgerEntry(
                    $from, EntryType::DEBIT, $dto->amountCents, $referenceId, self::debitKey($dto), $dto->description,
                );
                $credit = $this->walletRepository->appendLedgerEntry(
                    $to, EntryType::CREDIT, $dto->amountCents, $referenceId, self::creditKey($dto), $dto->description,
                );

                $this->transferRepository->create(
                    $referenceId, $from->id, $to->id, $dto->amountCents, $from->currency, PaymentStatus::COMPLETED,
                );

                // Transactional outbox: o evento só existe se a transferência for confirmada.
                $now = CarbonImmutable::now();
                $this->outboxRepository->enqueue(WebhookEvent::TRANSFER_COMPLETED, new TransferWebhookPayloadDTO(
                    referenceId: $referenceId,
                    fromUserId: $from->user_id,
                    toUserId: $to->user_id,
                    amountCents: $dto->amountCents,
                    currency: $from->currency,
                    status: PaymentStatus::COMPLETED,
                    occurredAt: $now->toIso8601String(),
                ), $now);

                return new TransferResultDTO(
                    $referenceId, $from->user_id, $to->user_id, $debit, $credit, replayed: false, toKey: $dto->toKey,
                );
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $e) {
            // Última barreira: a constraint unique de idempotency_key barrou uma duplicata concorrente.
            return $this->findExistingTransfer($dto, $toUserId) ?? throw $e;
        }
    }

    private function resolveRecipientId(TransferDTO $dto): int
    {
        if ($dto->toKey === null) {
            return $dto->toUserId ?? throw new InvalidArgumentException('Informe o destinatário (to_user_id ou to_key).');
        }

        if ($dto->toUserId !== null) {
            throw new InvalidArgumentException('Informe to_user_id ou to_key, não ambos.');
        }

        return ($this->userRepository->findByKey($dto->toKey) ?? throw new InvalidRecipientKeyException)->id;
    }

    private function findExistingTransfer(TransferDTO $dto, int $toUserId): ?TransferResultDTO
    {
        $debit = $this->walletRepository->findLedgerEntryByIdempotencyKey(self::debitKey($dto));
        if ($debit === null) {
            return null;
        }

        $credit = $this->walletRepository->findLedgerEntryByIdempotencyKey(self::creditKey($dto));

        $samePayload = $credit !== null
            && $debit->wallet?->user_id === $dto->fromUserId
            && $credit->wallet?->user_id === $toUserId
            && $debit->amount_cents === $dto->amountCents;

        if (! $samePayload) {
            throw new IdempotencyKeyConflictException('Idempotency-Key já utilizada com outros dados.');
        }

        return new TransferResultDTO(
            $debit->reference_id, $dto->fromUserId, $toUserId, $debit, $credit, replayed: true, toKey: $dto->toKey,
        );
    }

    private static function debitKey(TransferDTO $dto): string
    {
        return $dto->idempotencyKey.':debit';
    }

    private static function creditKey(TransferDTO $dto): string
    {
        return $dto->idempotencyKey.':credit';
    }
}
