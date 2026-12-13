<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\Finance\TransferRecurrence;
use App\Models\ScheduledTransfer;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\CursorPaginator;

interface ScheduledTransferRepositoryInterface
{
    public function create(
        int $userId,
        int $fromWalletId,
        int $toWalletId,
        int $amountCents,
        string $currency,
        TransferRecurrence $recurrence,
        CarbonImmutable $nextRunAt,
    ): ScheduledTransfer;

    /**
     * Agendamentos do usuário, do mais novo para o mais antigo (id UUIDv7).
     *
     * @return CursorPaginator<int, ScheduledTransfer>
     */
    public function paginateForUser(int $userId, int $perPage = 25, ?string $cursor = null): CursorPaginator;

    public function findByIdForUpdate(string $id): ?ScheduledTransfer;

    /**
     * Candidatos vencidos (só id e next_run_at), em ordem (next_run_at, id), depois do par $after. Sem lock:
     * cada um é reivindicado por lockDue() na própria transação.
     *
     * @param  array{0: CarbonImmutable, 1: string}|null  $after
     * @return list<ScheduledTransfer>
     */
    public function dueCandidates(CarbonImmutable $now, int $limit, ?array $after = null): array;

    /**
     * Trava o agendamento se ele ainda estiver vencido. PostgreSQL: FOR UPDATE SKIP LOCKED (outro processador
     * com a linha travada → null); demais drivers: lockForUpdate().
     */
    public function lockDue(string $id, CarbonImmutable $now): ?ScheduledTransfer;

    public function reschedule(ScheduledTransfer $schedule, CarbonImmutable $nextRunAt, ?string $lastError): void;

    public function markCompleted(ScheduledTransfer $schedule): void;

    public function markCancelled(ScheduledTransfer $schedule, ?string $lastError = null): void;

    public function recordError(string $id, string $lastError): void;
}
