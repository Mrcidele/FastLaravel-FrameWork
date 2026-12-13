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

Schedule::command('finance:process-outbox')->everyMinute()->withoutOverlapping()->onOneServer();
