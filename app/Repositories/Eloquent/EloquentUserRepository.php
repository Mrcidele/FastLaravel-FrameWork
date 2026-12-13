<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\User\CreateUserDTO;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;

final readonly class EloquentUserRepository implements UserRepositoryInterface
{
    public function create(CreateUserDTO $dto): User
    {
        // A senha é convertida em hash pelo cast 'hashed' do Model.
        return User::query()->create([
            'name' => $dto->name,
            'email' => $dto->email,
            'phone' => $dto->phone,
            'password' => $dto->password,
        ]);
    }

    public function findById(int $id): ?User
    {
        return User::query()->find($id);
    }

    public function findByEmail(string $email): ?User
    {
        return User::query()->where('email', $email)->first();
    }

    public function findByKey(string $key): ?User
    {
        if (str_contains($key, '@')) {
            return $this->findByEmail($key);
        }

        $matches = User::query()->where('phone', $key)->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }
}
