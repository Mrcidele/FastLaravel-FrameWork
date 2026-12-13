<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Http\Requests\Finance\CancelScheduledTransferRequest;
use LogicException;

final readonly class CancelScheduledTransferDTO
{
    public function __construct(
        public int $userId,
        public string $scheduleId,
    ) {}

    public static function fromRequest(CancelScheduledTransferRequest $request): self
    {
        /** @var array{schedule_id: string} $data */
        $data = $request->validated();

        $user = $request->user() ?? throw new LogicException('Cancelamento exige usuário autenticado.');

        return new self($user->id, $data['schedule_id']);
    }
}
