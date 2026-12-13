<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

interface ApiClientRepositoryInterface
{
    /**
     * Chave pública Ed25519 (hex) do parceiro ativo; null se inexistente ou inativo.
     */
    public function findActivePublicKeyHex(string $clientId): ?string;
}
