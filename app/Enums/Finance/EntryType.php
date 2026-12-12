<?php

declare(strict_types=1);

namespace App\Enums\Finance;

enum EntryType: string
{
    case CREDIT = 'credit';
    case DEBIT = 'debit';
}
