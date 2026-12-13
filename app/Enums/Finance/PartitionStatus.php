<?php

declare(strict_types=1);

namespace App\Enums\Finance;

enum PartitionStatus: string
{
    case CREATED = 'created';
    case EXISTING = 'existing';
    /** A partição default já tem linhas do mês: criar a partição exigiria mover lançamentos imutáveis. */
    case BLOCKED = 'blocked';
}
