<?php

declare(strict_types=1);

namespace App\Enums\Finance;

/**
 * Moedas em que um usuário pode abrir carteira (no máximo uma por moeda).
 */
enum Currency: string
{
    case BRL = 'BRL';
    case USD = 'USD';
    case EUR = 'EUR';
}
