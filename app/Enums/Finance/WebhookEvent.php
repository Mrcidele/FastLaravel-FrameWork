<?php

declare(strict_types=1);

namespace App\Enums\Finance;

enum WebhookEvent: string
{
    case TRANSFER_COMPLETED = 'transfer.completed';
    case TRANSFER_REFUNDED = 'transfer.refunded';
    case DEPOSIT_COMPLETED = 'deposit.completed';
    case WITHDRAWAL_REQUESTED = 'withdrawal.requested';
    case WALLET_EXCHANGED = 'wallet.exchanged';
}
