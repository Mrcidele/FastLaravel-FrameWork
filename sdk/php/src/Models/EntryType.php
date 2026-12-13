<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

enum EntryType: string
{
    case CREDIT = 'credit';
    case DEBIT = 'debit';
}
