<?php

declare(strict_types=1);

namespace App\Jobs\Finance;

use App\Services\Finance\ReconcileWalletsService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ReconcileWalletsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Libera a unicidade mesmo se um worker morrer no meio da execução. */
    public int $uniqueFor = 3600;

    public function handle(ReconcileWalletsService $service): void
    {
        $service->execute();
    }
}
