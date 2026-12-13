<?php

declare(strict_types=1);

namespace App\Enums\Finance;

enum OutboxStatus: string
{
    case PENDING = 'pending';
    case DELIVERED = 'delivered';
    /** Dead letter: esgotou as tentativas de entrega. */
    case FAILED = 'failed';
}
