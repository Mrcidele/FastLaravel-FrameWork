<?php

declare(strict_types=1);

namespace App\Services\User;

use App\DTOs\User\CreateUserDTO;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Support\Facades\DB;

final readonly class CreateUserService
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
    ) {}

    public function execute(CreateUserDTO $dto): User
    {
        return DB::transaction(
            fn (): User => $this->userRepository->create($dto),
            attempts: 3,
        );
    }
}
