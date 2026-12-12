<?php

declare(strict_types=1);

namespace App\DTOs\User;

use App\Http\Requests\User\StoreUserRequest;
use SensitiveParameter;

final readonly class CreateUserDTO
{
    public function __construct(
        public string $name,
        public string $email,
        #[SensitiveParameter]
        public string $password,
        public ?string $phone = null,
    ) {}

    public static function fromRequest(StoreUserRequest $request): self
    {
        /** @var array{name: string, email: string, password: string, phone?: string|null} $data */
        $data = $request->validated();

        return new self(
            name: $data['name'],
            email: $data['email'],
            password: $data['password'],
            phone: $data['phone'] ?? null,
        );
    }
}
