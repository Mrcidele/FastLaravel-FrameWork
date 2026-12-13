<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Http\Requests\Finance\WithdrawalRequest;
use LogicException;

final readonly class RequestWithdrawalDTO
{
    public function __construct(
        public int $userId,
        public int $amountCents,
        public string $destination,
        public string $idempotencyKey,
    ) {}

    public static function fromRequest(WithdrawalRequest $request): self
    {
        /** @var array{idempotency_key: string, amount_cents: int|string, destination: string} $data */
        $data = $request->validated();

        $user = $request->user() ?? throw new LogicException('Saque exige usuário autenticado.');

        return new self(
            userId: $user->id,
            amountCents: (int) $data['amount_cents'],
            destination: $data['destination'],
            idempotencyKey: $data['idempotency_key'],
        );
    }

    public function ledgerKey(): string
    {
        return $this->idempotencyKey.':withdrawal';
    }
}
