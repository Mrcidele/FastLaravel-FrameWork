<?php

declare(strict_types=1);

use App\Jobs\Finance\ReconcileWalletsJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new ReconcileWalletsJob)->dailyAt('02:00')->withoutOverlapping()->onOneServer();

// Cria com 2 meses de folga: uma execução mensal perdida não deixa o mês seguinte sem partição.
Schedule::command('finance:ensure-ledger-partitions')->monthlyOn(1, '03:00')->withoutOverlapping()->onOneServer();

Schedule::command('finance:process-outbox')->everyMinute()->withoutOverlapping()->onOneServer();

// FOR UPDATE SKIP LOCKED: uma execução atrasada em paralelo pula as linhas já reivindicadas.
Schedule::command('finance:process-scheduled')->everyMinute()->withoutOverlapping()->onOneServer();
