<?php

declare(strict_types=1);

namespace App\Console\Commands\Finance;

use App\Jobs\Finance\ReconcileWalletsJob;
use App\Services\Finance\ReconcileWalletsService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;

final class ReconcileWalletsCommand extends Command
{
    /** @var string */
    protected $signature = 'finance:reconcile-wallets
        {--sync : Executa agora e retorna falha se houver qualquer divergência}';

    /** @var string */
    protected $description = 'Reconcilia o saldo de cada carteira com a soma do ledger';

    public function handle(ReconcileWalletsService $service, Dispatcher $bus): int
    {
        if (! $this->option('sync')) {
            $bus->dispatch(new ReconcileWalletsJob);
            $this->components->info('Reconciliação enfileirada.');

            return self::SUCCESS;
        }

        $report = $service->execute();

        $this->components->info("Carteiras auditadas: {$report->auditedCount} (motor: {$report->engine})");

        if ($report->isClean()) {
            $this->components->info('Nenhuma divergência encontrada.');

            return self::SUCCESS;
        }

        if ($report->discrepanciesCount > 0) {
            $this->components->error("Divergências encontradas: {$report->discrepanciesCount}");
            $this->table(
                ['wallet_id', 'user_id', 'saldo gravado', 'saldo do ledger', 'diferença'],
                array_map(static fn ($s): array => [
                    $s->walletId, $s->userId, $s->storedBalanceCents, $s->ledgerBalanceCents, $s->differenceCents(),
                ], $report->discrepancies),
            );
        }

        if ($report->chainViolationsCount > 0) {
            $this->components->error("Cadeias de hash violadas: {$report->chainViolationsCount}");
            $this->table(
                ['wallet_id', 'user_id', 'violação', 'lançamento'],
                array_map(static fn ($v): array => [
                    $v->walletId, $v->userId, $v->status->value, $v->entryId ?? '-',
                ], $report->chainViolations),
            );
        }

        return self::FAILURE;
    }
}
