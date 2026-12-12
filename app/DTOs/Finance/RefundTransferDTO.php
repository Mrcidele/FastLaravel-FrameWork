<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Http\Requests\Finance\RefundTransferRequest;
use LogicException;

final readonly class RefundTransferDTO
{
    public function __construct(
        public string $referenceId,
        public int $actorUserId,
        public string $idempotencyKey,
    ) {}

    public static function fromRequest(RefundTransferRequest $request): self
    {
        /** @var array{reference_id: string, idempotency_key: string} $data */
        $data = $request->validated();

        $user = $request->user() ?? throw new LogicException('Estorno exige usuário autenticado.');

        return new self(
            referenceId: $data['reference_id'],
            actorUserId: $user->id,
            idempotencyKey: $data['idempotency_key'],
        );
    }
}
