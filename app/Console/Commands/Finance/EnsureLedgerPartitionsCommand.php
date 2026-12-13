<?php

declare(strict_types=1);

namespace App\Console\Commands\Finance;

use App\DTOs\Finance\LedgerPartitionResultDTO;
use App\Enums\Finance\PartitionStatus;
use App\Services\Finance\LedgerPartitionService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

final class EnsureLedgerPartitionsCommand extends Command
{
    /** @var string */
    protected $signature = 'finance:ensure-ledger-partitions {--months=2 : Quantos meses à frente do atual garantir}';

    /** @var string */
    protected $description = 'Garante as partições mensais de ledger_entries no PostgreSQL (mês atual + próximos)';

    public function handle(LedgerPartitionService $service): int
    {
        if (! $service->isSupported()) {
            $this->components->info('ledger_entries não é particionada neste banco (só no PostgreSQL); nada a fazer.');

            return self::SUCCESS;
        }

        $months = filter_var($this->option('months'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 24]]);
        if ($months === false) {
            $this->components->error('--months deve ser um inteiro entre 0 e 24.');

            return self::INVALID;
        }

        $results = $service->ensure(CarbonImmutable::now(), $months);

        $this->table(['partição', 'mês', 'status'], array_map(
            static fn (LedgerPartitionResultDTO $r): array => [$r->name, $r->month, $r->status->value],
            $results,
        ));

        $blocked = array_filter($results, static fn (LedgerPartitionResultDTO $r): bool => $r->status === PartitionStatus::BLOCKED);
        if ($blocked !== []) {
            $this->components->error('Há meses com lançamentos na partição default; veja o log critical.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
