<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\ScheduledRunSummaryDTO;
use App\DTOs\Finance\TransferDTO;
use App\Models\ScheduledTransfer;
use App\Repositories\Contracts\ScheduledTransferRepositoryInterface;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Executa os agendamentos vencidos. Os candidatos vêm em lotes de $batchSize (ordem next_run_at, id) e cada um
 * é reivindicado na própria transação com FOR UPDATE SKIP LOCKED (PostgreSQL): processadores paralelos pulam
 * as linhas uns dos outros e nenhuma transação segura locks de carteira de vários agendamentos. Ordem de locks:
 * scheduled_transfers → wallets (as do TransferFundsService).
 */
final readonly class ProcessScheduledTransfersService
{
    public const int DEFAULT_BATCH_SIZE = 50;

    public const string DESCRIPTION = 'Transferência agendada';

    // Namespace fixo do UUIDv5: a mesma execução gera sempre a mesma Idempotency-Key.
    private const string IDEMPOTENCY_NAMESPACE = '046e2f89-4f19-467e-9f58-76be1c997905';

    private const string EXECUTED = 'executed';

    private const string FAILED = 'failed';

    private const string SKIPPED = 'skipped';

    public function __construct(
        private ScheduledTransferRepositoryInterface $scheduledTransferRepository,
        private TransferFundsService $transferService,
        private LoggerInterface $logger,
    ) {}

    public function processDue(?CarbonImmutable $now = null, int $batchSize = self::DEFAULT_BATCH_SIZE): ScheduledRunSummaryDTO
    {
        $now ??= CarbonImmutable::now();
        $counts = [self::EXECUTED => 0, self::FAILED => 0, self::SKIPPED => 0];
        $after = null;

        do {
            $batch = $this->scheduledTransferRepository->dueCandidates($now, $batchSize, $after);

            foreach ($batch as $candidate) {
                $counts[$this->runOne($candidate->id, $now)]++;
                $after = [$candidate->next_run_at, $candidate->id];
            }
        } while (count($batch) === $batchSize);

        return new ScheduledRunSummaryDTO($counts[self::EXECUTED], $counts[self::FAILED], $counts[self::SKIPPED]);
    }

    /**
     * UUIDv5 de "{id}:{next_run_at Unix}": reprocessar a mesma ocorrência repete a chave e o
     * TransferFundsService devolve a transferência original em vez de debitar de novo.
     */
    public static function idempotencyKey(ScheduledTransfer $schedule): string
    {
        return Uuid::uuid5(self::IDEMPOTENCY_NAMESPACE, "{$schedule->id}:{$schedule->next_run_at->timestamp}")->toString();
    }

    /**
     * @return self::EXECUTED|self::FAILED|self::SKIPPED
     */
    private function runOne(string $id, CarbonImmutable $now): string
    {
        try {
            return DB::transaction(function () use ($id, $now): string {
                // null: outro processador está com a linha, ou ela já foi executada/cancelada.
                $schedule = $this->scheduledTransferRepository->lockDue($id, $now);
                if ($schedule === null) {
                    return self::SKIPPED;
                }

                $error = $this->transfer($schedule);
                $next = self::nextRunAfter($schedule, $now);

                // A ocorrência é consumida mesmo com recusa de negócio (saldo, limite, velocity...): o erro fica
                // em last_error. Única sem sucesso → cancelled.
                match (true) {
                    $next !== null => $this->scheduledTransferRepository->reschedule($schedule, $next, $error),
                    $error === null => $this->scheduledTransferRepository->markCompleted($schedule),
                    default => $this->scheduledTransferRepository->markCancelled($schedule, $error),
                };

                return $error === null ? self::EXECUTED : self::FAILED;
            });
        } catch (Throwable $e) {
            // Falha de infraestrutura: nada foi gravado; a mesma ocorrência (mesma chave) volta no próximo ciclo.
            $this->logger->error('Falha ao processar transferência agendada.', [
                'scheduled_transfer_id' => $id,
                'exception' => $e::class,
            ]);
            $this->scheduledTransferRepository->recordError($id, 'Falha temporária; nova tentativa no próximo ciclo.');

            return self::FAILED;
        }
    }

    /**
     * @return string|null mensagem da recusa de negócio; null = transferência feita (ou já feita antes)
     */
    private function transfer(ScheduledTransfer $schedule): ?string
    {
        $toUserId = $schedule->toWallet?->user_id;
        if ($toUserId === null) {
            return 'Carteira de destino não encontrada.';
        }

        try {
            $this->transferService->execute(new TransferDTO(
                fromUserId: $schedule->user_id,
                toUserId: $toUserId,
                amountCents: $schedule->amount_cents,
                idempotencyKey: self::idempotencyKey($schedule),
                description: self::DESCRIPTION,
            ));
        } catch (DomainException|InvalidArgumentException $e) {
            // A transação aninhada (savepoint) do TransferFundsService já foi desfeita.
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Próxima ocorrência depois de agora: execuções perdidas (processador parado) não são repetidas em rajada.
     */
    private static function nextRunAfter(ScheduledTransfer $schedule, CarbonImmutable $now): ?CarbonImmutable
    {
        $next = $schedule->next_run_at;
        do {
            $next = $schedule->recurrence->nextAfter($next);
        } while ($next !== null && $next->lessThanOrEqualTo($now));

        return $next;
    }
}
