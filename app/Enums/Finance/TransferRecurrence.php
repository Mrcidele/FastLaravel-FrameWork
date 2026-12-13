<?php

declare(strict_types=1);

namespace App\Enums\Finance;

use Carbon\CarbonImmutable;

enum TransferRecurrence: string
{
    case ONCE = 'once';
    case WEEKLY = 'weekly';
    case MONTHLY = 'monthly';

    /**
     * Próxima execução depois de $runAt; null quando não há recorrência. Mensal sem overflow:
     * 31/01 vira 28/02 (e o dia 28 passa a ser a âncora).
     */
    public function nextAfter(CarbonImmutable $runAt): ?CarbonImmutable
    {
        return match ($this) {
            self::ONCE => null,
            self::WEEKLY => $runAt->addWeek(),
            self::MONTHLY => $runAt->addMonthNoOverflow(),
        };
    }
}
