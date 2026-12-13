<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Enums\Finance\Currency;
use App\Http\Requests\Finance\ExchangeCurrencyRequest;
use LogicException;

final readonly class ExchangeCurrencyDTO
{
    public function __construct(
        public int $userId,
        public Currency $fromCurrency,
        public Currency $toCurrency,
        public int $amountCents,
        public int $rateMicros,
        public string $idempotencyKey,
    ) {}

    public static function fromRequest(ExchangeCurrencyRequest $request): self
    {
        /** @var array{idempotency_key: string, from_currency: string, to_currency: string, amount_cents: int|string, rate_micros: int|string} $data */
        $data = $request->validated();

        $user = $request->user() ?? throw new LogicException('Câmbio exige usuário autenticado.');

        return new self(
            userId: $user->id,
            fromCurrency: Currency::from($data['from_currency']),
            toCurrency: Currency::from($data['to_currency']),
            amountCents: (int) $data['amount_cents'],
            rateMicros: (int) $data['rate_micros'],
            idempotencyKey: $data['idempotency_key'],
        );
    }

    public function debitKey(): string
    {
        return $this->idempotencyKey.':exchange_debit';
    }

    public function creditKey(): string
    {
        return $this->idempotencyKey.':exchange_credit';
    }
}
