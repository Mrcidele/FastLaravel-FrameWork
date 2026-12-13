<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\DepositResultDTO;
use App\DTOs\Finance\DepositWebhookPayloadDTO;
use App\DTOs\Finance\ProcessDepositDTO;
use App\Enums\Finance\EntryType;
use App\Enums\Finance\WebhookEvent;
use App\Exceptions\Finance\CurrencyMismatchException;
use App\Exceptions\Finance\IdempotencyKeyConflictException;
use App\Exceptions\Finance\WalletNotFoundException;
use App\Repositories\Contracts\OutboxWebhookRepositoryInterface;
use App\Repositories\Contracts\WalletRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cash-in: credita a carteira a partir do webhook do provedor, idempotente por external_transaction_id.
 */
final readonly class ProcessDepositService
{
    public function __construct(
        private WalletRepositoryInterface $walletRepository,
        private OutboxWebhookRepositoryInterface $outboxRepository,
    ) {}

    public function execute(ProcessDepositDTO $dto): DepositResultDTO
    {
        // Reentrega do provedor não abre transação nem trava a carteira.
        $existing = $this->findExisting($dto);
        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($dto): DepositResultDTO {
                $wallet = $this->walletRepository->findByUserIdForUpdate($dto->userId)
                    ?? throw new WalletNotFoundException('Carteira de destino não encontrada.');

                // Rechecagem com a carteira travada: uma reentrega concorrente pode ter concluído antes.
                $existing = $this->findExisting($dto);
                if ($existing !== null) {
                    return $existing;
                }

                if ($wallet->currency !== $dto->currency) {
                    throw new CurrencyMismatchException('A moeda do depósito difere da moeda da carteira.');
                }

                $referenceId = (string) Str::uuid7();
                $credit = $this->walletRepository->appendLedgerEntry(
                    $wallet, EntryType::CREDIT, $dto->amountCents, $referenceId, $dto->idempotencyKey(),
                    "Depósito {$dto->externalTransactionId}",
                );

                $now = CarbonImmutable::now();
                $this->outboxRepository->enqueue(WebhookEvent::DEPOSIT_COMPLETED, new DepositWebhookPayloadDTO(
                    referenceId: $referenceId,
                    externalTransactionId: $dto->externalTransactionId,
                    userId: $wallet->user_id,
                    amountCents: $dto->amountCents,
                    currency: $wallet->currency,
                    occurredAt: $now->toIso8601String(),
                ), $now);

                return new DepositResultDTO($referenceId, $dto->externalTransactionId, $wallet->currency, $credit, replayed: false);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $e) {
            // A unicidade de idempotency_key barrou uma reentrega concorrente.
            return $this->findExisting($dto) ?? throw $e;
        }
    }

    private function findExisting(ProcessDepositDTO $dto): ?DepositResultDTO
    {
        $credit = $this->walletRepository->findLedgerEntryByIdempotencyKey($dto->idempotencyKey());
        if ($credit === null) {
            return null;
        }

        $samePayload = $credit->type === EntryType::CREDIT
            && $credit->wallet?->user_id === $dto->userId
            && $credit->wallet->currency === $dto->currency
            && $credit->amount_cents === $dto->amountCents;

        if (! $samePayload) {
            throw new IdempotencyKeyConflictException('external_transaction_id já utilizado com outros dados.');
        }

        return new DepositResultDTO($credit->reference_id, $dto->externalTransactionId, $dto->currency, $credit, replayed: true);
    }
}
