<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Enums\Finance\TransferRecurrence;
use App\Http\Requests\Finance\CreateScheduledTransferRequest;
use Carbon\CarbonImmutable;
use LogicException;

final readonly class CreateScheduledTransferDTO
{
    public function __construct(
        public int $userId,
        public int $toUserId,
        public int $amountCents,
        public TransferRecurrence $recurrence,
        public CarbonImmutable $nextRunAt,
    ) {}

    public static function fromRequest(CreateScheduledTransferRequest $request): self
    {
        /** @var array{to_user_id: int|string, amount_cents: int|string, recurrence: string, next_run_at: string} $data */
        $data = $request->validated();

        $user = $request->user() ?? throw new LogicException('Agendamento exige usuário autenticado.');

        return new self(
            userId: $user->id,
            toUserId: (int) $data['to_user_id'],
            amountCents: (int) $data['amount_cents'],
            recurrence: TransferRecurrence::from($data['recurrence']),
            // Segundos inteiros: next_run_at entra na Idempotency-Key de cada execução.
            nextRunAt: CarbonImmutable::parse($data['next_run_at'])->utc()->startOfSecond(),
        );
    }
}
