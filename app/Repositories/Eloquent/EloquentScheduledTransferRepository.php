<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\Finance\ScheduledTransferStatus;
use App\Enums\Finance\TransferRecurrence;
use App\Exceptions\Finance\InvalidTransferStateException;
use App\Models\ScheduledTransfer;
use App\Repositories\Contracts\ScheduledTransferRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\CursorPaginator;

final readonly class EloquentScheduledTransferRepository implements ScheduledTransferRepositoryInterface
{
    public function __construct(
        private ScheduledTransfer $model,
    ) {}

    public function create(
        int $userId,
        int $fromWalletId,
        int $toWalletId,
        int $amountCents,
        string $currency,
        TransferRecurrence $recurrence,
        CarbonImmutable $nextRunAt,
    ): ScheduledTransfer {
        return $this->model->newQuery()->create([
            'user_id' => $userId,
            'from_wallet_id' => $fromWalletId,
            'to_wallet_id' => $toWalletId,
            'amount_cents' => $amountCents,
            'currency' => $currency,
            'recurrence' => $recurrence,
            'next_run_at' => $nextRunAt,
        ]);
    }

    public function paginateForUser(int $userId, int $perPage = 25, ?string $cursor = null): CursorPaginator
    {
        return $this->model->newQuery()
            ->with('toWallet:id,user_id')
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->cursorPaginate($perPage, ['*'], 'cursor', $cursor);
    }

    public function findByIdForUpdate(string $id): ?ScheduledTransfer
    {
        return $this->model->newQuery()->with('toWallet:id,user_id')->whereKey($id)->lockForUpdate()->first();
    }

    public function dueCandidates(CarbonImmutable $now, int $limit, ?array $after = null): array
    {
        $query = $this->model->newQuery()
            ->select(['id', 'next_run_at'])
            ->where('status', ScheduledTransferStatus::SCHEDULED)
            ->where('next_run_at', '<=', $now);

        if ($after !== null) {
            [$afterRunAt, $afterId] = $after;
            $query->where(static fn ($query) => $query
                ->where('next_run_at', '>', $afterRunAt)
                ->orWhere(static fn ($query) => $query->where('next_run_at', $afterRunAt)->where('id', '>', $afterId)));
        }

        return array_values($query->orderBy('next_run_at')->orderBy('id')->limit($limit)->get()->all());
    }

    public function lockDue(string $id, CarbonImmutable $now): ?ScheduledTransfer
    {
        $query = $this->model->newQuery()
            ->whereKey($id)
            ->where('status', ScheduledTransferStatus::SCHEDULED)
            ->where('next_run_at', '<=', $now);

        $query = $this->model->getConnection()->getDriverName() === 'pgsql'
            ? $query->lock('FOR UPDATE SKIP LOCKED')
            : $query->lockForUpdate();

        return $query->with('toWallet:id,user_id')->first();
    }

    public function reschedule(ScheduledTransfer $schedule, CarbonImmutable $nextRunAt, ?string $lastError): void
    {
        $schedule->forceFill(['next_run_at' => $nextRunAt, 'last_error' => $lastError])->save();
    }

    public function markCompleted(ScheduledTransfer $schedule): void
    {
        $this->transition($schedule, ScheduledTransferStatus::COMPLETED, null);
    }

    public function markCancelled(ScheduledTransfer $schedule, ?string $lastError = null): void
    {
        $this->transition($schedule, ScheduledTransferStatus::CANCELLED, $lastError);
    }

    public function recordError(string $id, string $lastError): void
    {
        $this->model->newQuery()->whereKey($id)->update(['last_error' => $lastError, 'updated_at' => CarbonImmutable::now()]);
    }

    private function transition(ScheduledTransfer $schedule, ScheduledTransferStatus $target, ?string $lastError): void
    {
        if (! $schedule->status->canTransitionTo($target)) {
            throw new InvalidTransferStateException(
                "Agendamento {$schedule->status->value} não pode passar para {$target->value}.",
            );
        }

        $schedule->forceFill(['status' => $target, 'last_error' => $lastError])->save();
    }
}
