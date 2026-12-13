<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\ExchangeCurrencyDTO;
use App\DTOs\Finance\ExchangeResultDTO;
use App\DTOs\Finance\ExchangeWebhookPayloadDTO;
use App\Enums\Finance\EntryType;
use App\Enums\Finance\WebhookEvent;
use App\Exceptions\Finance\IdempotencyKeyConflictException;
use App\Exceptions\Finance\InsufficientFundsException;
use App\Exceptions\Finance\InvalidExchangeException;
use App\Exceptions\Finance\WalletNotFoundException;
use App\Repositories\Contracts\OutboxWebhookRepositoryInterface;
use App\Repositories\Contracts\WalletRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Câmbio entre duas carteiras do mesmo usuário: DEBIT na origem e CREDIT na destino com o mesmo
 * reference_id, cada lançamento encadeado na cadeia HMAC da própria carteira.
 */
final readonly class ExchangeCurrencyService
{
    public const string RATE_SCALE = '1000000';

    public function __construct(
        private WalletRepositoryInterface $walletRepository,
        private OutboxWebhookRepositoryInterface $outboxRepository,
    ) {}

    /**
     * converted_cents = ⌊amount_cents × rate_micros / 1.000.000⌋ em aritmética decimal exata (bcmath,
     * escala 0 trunca): o resto de centavo fica na origem, nunca é criado na destino.
     */
    public static function convert(int $amountCents, int $rateMicros): int
    {
        return (int) bcdiv(bcmul((string) $amountCents, (string) $rateMicros, 0), self::RATE_SCALE, 0);
    }

    public function execute(ExchangeCurrencyDTO $dto): ExchangeResultDTO
    {
        if ($dto->fromCurrency === $dto->toCurrency) {
            throw new InvalidExchangeException('As moedas de origem e destino devem ser diferentes.');
        }
        if ($dto->amountCents <= 0 || $dto->rateMicros <= 0) {
            throw new InvalidExchangeException('Valor e taxa do câmbio devem ser maiores que zero.');
        }

        $convertedCents = self::convert($dto->amountCents, $dto->rateMicros);
        if ($convertedCents < 1) {
            throw new InvalidExchangeException('O valor convertido é menor que 1 centavo.');
        }

        $existing = $this->findExisting($dto, $convertedCents);
        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($dto, $convertedCents): ExchangeResultDTO {
                // As duas carteiras do usuário, travadas em ordem crescente de id.
                $wallets = $this->walletRepository->findByUserIdAndCurrenciesForUpdate(
                    $dto->userId, [$dto->fromCurrency->value, $dto->toCurrency->value],
                );

                $existing = $this->findExisting($dto, $convertedCents);
                if ($existing !== null) {
                    return $existing;
                }

                $from = $wallets[$dto->fromCurrency->value]
                    ?? throw new WalletNotFoundException("Carteira {$dto->fromCurrency->value} não encontrada.");
                $to = $wallets[$dto->toCurrency->value]
                    ?? throw new WalletNotFoundException("Carteira {$dto->toCurrency->value} não encontrada.");

                if ($from->balance_cents < $dto->amountCents) {
                    throw new InsufficientFundsException('Saldo insuficiente para o câmbio.');
                }

                $referenceId = (string) Str::uuid7();
                $rate = bcdiv((string) $dto->rateMicros, self::RATE_SCALE, 6);
                $description = "Câmbio {$dto->fromCurrency->value}→{$dto->toCurrency->value} (taxa {$rate})";

                $debit = $this->walletRepository->appendLedgerEntry(
                    $from, EntryType::DEBIT, $dto->amountCents, $referenceId, $dto->debitKey(), $description,
                );
                $credit = $this->walletRepository->appendLedgerEntry(
                    $to, EntryType::CREDIT, $convertedCents, $referenceId, $dto->creditKey(), $description,
                );

                $now = CarbonImmutable::now();
                $this->outboxRepository->enqueue(WebhookEvent::WALLET_EXCHANGED, new ExchangeWebhookPayloadDTO(
                    referenceId: $referenceId,
                    userId: $dto->userId,
                    fromCurrency: $dto->fromCurrency->value,
                    toCurrency: $dto->toCurrency->value,
                    amountCents: $dto->amountCents,
                    convertedCents: $convertedCents,
                    rateMicros: $dto->rateMicros,
                    occurredAt: $now->toIso8601String(),
                ), $now);

                return new ExchangeResultDTO(
                    $referenceId, $dto->fromCurrency, $dto->toCurrency, $dto->rateMicros, $debit, $credit, replayed: false,
                );
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $e) {
            return $this->findExisting($dto, $convertedCents) ?? throw $e;
        }
    }

    private function findExisting(ExchangeCurrencyDTO $dto, int $convertedCents): ?ExchangeResultDTO
    {
        $debit = $this->walletRepository->findLedgerEntryByIdempotencyKey($dto->debitKey());
        if ($debit === null) {
            return null;
        }

        $credit = $this->walletRepository->findLedgerEntryByIdempotencyKey($dto->creditKey());

        $samePayload = $credit !== null
            && $debit->wallet?->user_id === $dto->userId
            && $debit->wallet->currency === $dto->fromCurrency->value
            && $credit->wallet?->currency === $dto->toCurrency->value
            && $debit->amount_cents === $dto->amountCents
            && $credit->amount_cents === $convertedCents;

        if (! $samePayload) {
            throw new IdempotencyKeyConflictException('Idempotency-Key já utilizada com outros dados.');
        }

        return new ExchangeResultDTO(
            $debit->reference_id, $dto->fromCurrency, $dto->toCurrency, $dto->rateMicros, $debit, $credit, replayed: true,
        );
    }
}
