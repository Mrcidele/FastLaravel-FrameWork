<?php

declare(strict_types=1);

namespace App\Exceptions\Finance;

use DomainException;

/**
 * Chave de destino inexistente, ambígua ou sem carteira. A mensagem é sempre a mesma para não permitir
 * enumeração de contas.
 */
final class InvalidRecipientKeyException extends DomainException
{
    public const string MESSAGE = 'Chave de destino inválida.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
