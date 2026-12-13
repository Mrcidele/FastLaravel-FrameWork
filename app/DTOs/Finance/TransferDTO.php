<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Http\Requests\Finance\TransferFundsRequest;
use LogicException;

final readonly class TransferDTO
{
    public function __construct(
        public int $fromUserId,
        public ?int $toUserId,
        public int $amountCents,
        public string $idempotencyKey,
        public string $description,
        // Alternativa ao toUserId (e-mail ou telefone normalizado); resolvida no TransferFundsService.
        public ?string $toKey = null,
    ) {}

    public static function fromRequest(TransferFundsRequest $request): self
    {
        /** @var array{to_user_id?: int|string, to_key?: string, amount_cents: int|string, description: string, idempotency_key: string} $data */
        $data = $request->validated();

        $user = $request->user() ?? throw new LogicException('Transferência exige usuário autenticado.');

        return new self(
            fromUserId: $user->id,
            toUserId: isset($data['to_user_id']) ? (int) $data['to_user_id'] : null,
            amountCents: (int) $data['amount_cents'],
            idempotencyKey: $data['idempotency_key'],
            description: $data['description'],
            toKey: $data['to_key'] ?? null,
        );
    }
}
