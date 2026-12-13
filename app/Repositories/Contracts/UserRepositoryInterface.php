<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\User\CreateUserDTO;
use App\Models\User;

interface UserRepositoryInterface
{
    public function create(CreateUserDTO $dto): User;

    public function findById(int $id): ?User;

    public function findByEmail(string $email): ?User;

    /**
     * Chave já normalizada: e-mail em minúsculas ou telefone só com dígitos. Telefone compartilhado por
     * mais de um usuário é ambíguo e devolve null.
     */
    public function findByKey(string $key): ?User;
}
