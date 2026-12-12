<?php

declare(strict_types=1);

namespace App\Services\User;

use App\DTOs\User\CreateUserDTO;
use App\Events\User\UserRegistered;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class CreateUserService
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
    ) {}

    public function execute(CreateUserDTO $dto): User
    {
        $lockKey = 'register_user:'.hash('sha256', $dto->email);

        return Cache::lock($lockKey, 10)->block(5, function () use ($dto): User {
            return DB::transaction(function () use ($dto): User {
                if ($this->userRepository->findByEmail($dto->email) !== null) {
                    throw ValidationException::withMessages([
                        'email' => ['Este e-mail já está em uso.'],
                    ]);
                }

                $user = $this->userRepository->create($dto);
                UserRegistered::dispatch($user);

                return $user;
            }, attempts: 3);
        });
    }
}
