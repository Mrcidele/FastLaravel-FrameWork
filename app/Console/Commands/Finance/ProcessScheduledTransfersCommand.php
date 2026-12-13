<?php

declare(strict_types=1);

namespace App\Console\Commands\Finance;

use App\Services\Finance\ProcessScheduledTransfersService;
use Illuminate\Console\Command;

final class ProcessScheduledTransfersCommand extends Command
{
    /** @var string */
    protected $signature = 'finance:process-scheduled {--batch=50 : Tamanho de cada lote de agendamentos vencidos}';

    /** @var string */
    protected $description = 'Executa as transferências agendadas vencidas (FOR UPDATE SKIP LOCKED no PostgreSQL)';

    public function handle(ProcessScheduledTransfersService $service): int
    {
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($batch === false) {
            $this->components->error('--batch deve ser um inteiro entre 1 e 1000.');

            return self::INVALID;
        }

        $summary = $service->processDue(batchSize: $batch);

        $this->components->info(sprintf(
            'Agendamentos: %d executados, %d recusados, %d pulados.',
            $summary->executed, $summary->failed, $summary->skipped,
        ));

        return self::SUCCESS;
    }
}
