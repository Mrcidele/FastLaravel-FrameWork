<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ScheduledTransfer;

/**
 * Anti-IDOR: só o dono do agendamento o cancela. Recebe o id do usuário (como os DTOs), não o model.
 */
final readonly class ScheduledTransferPolicy
{
    public function cancel(int $userId, ScheduledTransfer $schedule): bool
    {
        return $schedule->user_id === $userId;
    }
}
