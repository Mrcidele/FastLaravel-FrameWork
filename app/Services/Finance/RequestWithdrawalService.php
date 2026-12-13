<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\RequestWithdrawalDTO;
use App\DTOs\Finance\WithdrawalResultDTO;
use App\DTOs\Finance\WithdrawalWebhookPayloadDTO;
use App\Enums\Finance\EntryType;
use App\Enums\Finance\WebhookEvent;
use App\Exceptions\Finance\IdempotencyKeyConflictException;
use App\Exceptions\Finance\InsufficientFundsException;
use App\Exceptions\Finance\WalletNotFoundException;
use App\Repositories\Contracts\OutboxWebhookRepositoryInterface;
use App\Repositories\Contracts\WalletRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Cash-out: debita na hora (bloqueio preventivo contra gasto duplo) e pede o pagamento externo via outbox.
 */
final readonly class RequestWithdrawalService
{
    public function __construct(
        private WalletRepositoryInterface $walletRepository,
        private OutboxWebhookRepositoryInterface $outboxRepository,
        private TransactionPolicyGuardService $policyGuard,
    ) {}

    public function execute(RequestWithdrawalDTO $dto): WithdrawalResultDTO
    {
        if ($dto->amountCents <= 0) {
            throw new InvalidArgumentException('O valor do saque deve ser maior que zero.');
        }

        $existing = $this->findExisting($dto);
        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($dto): WithdrawalResultDTO {
                $wallet = $this->walletRepository->findByUserIdForUpdate($dto->userId)
                    ?? throw new WalletNotFoundException('Carteira não encontrada.');

                $existing = $this->findExisting($dto);
                if ($existing !== null) {
                    return $existing;
                }

                $this->policyGuard->assertWithdrawalAllowed($wallet, $dto->destination, $dto->amountCents);

                // Saldo lido com a carteira travada: dois saques simultâneos não gastam o mesmo dinheiro.
                if ($wallet->balance_cents < $dto->amountCents) {
                    throw new InsufficientFundsException('Saldo insuficiente para o saque.');
                }

                $referenceId = (string) Str::uuid7();
                $debit = $this->walletRepository->appendLedgerEntry(
                    $wallet, EntryType::DEBIT, $dto->amountCents, $referenceId, $dto->ledgerKey(), 'Saque solicitado',
                );

                $now = CarbonImmutable::now();
                $this->outboxRepository->enqueue(WebhookEvent::WITHDRAWAL_REQUESTED, new WithdrawalWebhookPayloadDTO(
                    referenceId: $referenceId,
                    userId: $wallet->user_id,
                    amountCents: $dto->amountCents,
                    currency: $wallet->currency,
                    destination: $dto->destination,
                    occurredAt: $now->toIso8601String(),
                ), $now);

                return new WithdrawalResultDTO($referenceId, $wallet->currency, $debit, replayed: false);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $e) {
            return $this->findExisting($dto) ?? throw $e;
        }
    }

    private function findExisting(RequestWithdrawalDTO $dto): ?WithdrawalResultDTO
    {
        $debit = $this->walletRepository->findLedgerEntryByIdempotencyKey($dto->ledgerKey());
        if ($debit === null) {
            return null;
        }

        $samePayload = $debit->type === EntryType::DEBIT
            && $debit->wallet?->user_id === $dto->userId
            && $debit->amount_cents === $dto->amountCents;

        if (! $samePayload) {
            throw new IdempotencyKeyConflictException('Idempotency-Key já utilizada com outros dados.');
        }

        return new WithdrawalResultDTO($debit->reference_id, $debit->wallet->currency, $debit, replayed: true);
    }
}
