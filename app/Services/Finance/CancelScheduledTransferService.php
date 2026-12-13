<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\CancelScheduledTransferDTO;
use App\Enums\Finance\ScheduledTransferStatus;
use App\Models\ScheduledTransfer;
use App\Policies\ScheduledTransferPolicy;
use App\Repositories\Contracts\ScheduledTransferRepositoryInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

final readonly class CancelScheduledTransferService
{
    public function __construct(
        private ScheduledTransferRepositoryInterface $scheduledTransferRepository,
        private ScheduledTransferPolicy $policy,
    ) {}

    /**
     * A linha travada espera um processamento em andamento: o cancelamento vale a partir da próxima execução.
     * Cancelar de novo devolve o agendamento inalterado; concluído → 409.
     */
    public function execute(CancelScheduledTransferDTO $dto): ScheduledTransfer
    {
        return DB::transaction(function () use ($dto): ScheduledTransfer {
            $schedule = $this->scheduledTransferRepository->findByIdForUpdate($dto->scheduleId)
                ?? throw (new ModelNotFoundException)->setModel(ScheduledTransfer::class, [$dto->scheduleId]);

            if (! $this->policy->cancel($dto->userId, $schedule)) {
                throw new AuthorizationException('Apenas o dono pode cancelar este agendamento.');
            }

            if ($schedule->status !== ScheduledTransferStatus::CANCELLED) {
                $this->scheduledTransferRepository->markCancelled($schedule);
            }

            return $schedule;
        });
    }
}
