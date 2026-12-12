<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\DTOs\User\CreateUserDTO;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

final class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Rota pública (cadastro); ajuste para Policy/Gate quando houver rota autenticada
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');
        $email = $this->input('email');
        $phone = $this->input('phone');

        $this->merge([
            'name' => is_string($name) ? trim($name) : $name,
            'email' => is_string($email) ? strtolower(trim($email)) : $email,
            'phone' => is_string($phone) ? (preg_replace('/\D+/', '', $phone) ?: null) : $phone,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => [
                'required',
                'string',
                app()->isProduction() ? 'email:rfc,dns' : 'email:rfc',
                'max:255',
                'unique:users,email',
            ],
            'password' => ['required', 'string', 'max:255', 'confirmed', Password::defaults()],
            'phone' => ['nullable', 'string', 'max:20'],
        ];
    }

    public function toDto(): CreateUserDTO
    {
        return CreateUserDTO::fromRequest($this);
    }
}
