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
}
