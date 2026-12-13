<?php

declare(strict_types=1);

namespace App\Enums\Finance;

enum WebhookEvent: string
{
    case TRANSFER_COMPLETED = 'transfer.completed';
    case TRANSFER_REFUNDED = 'transfer.refunded';
}
