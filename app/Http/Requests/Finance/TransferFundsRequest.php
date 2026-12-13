<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\DTOs\Finance\TransferDTO;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class TransferFundsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $description = $this->input('description');

        $data = [
            // Sempre do header: um "idempotency_key" enviado no corpo é sobrescrito.
            'idempotency_key' => $this->header('Idempotency-Key'),
            'description' => is_string($description) ? trim($description) : $description,
        ];

        if ($this->has('to_key')) {
            $data['to_key'] = self::normalizeKey($this->input('to_key'));
        }

        $this->merge($data);
    }

    /**
     * E-mail: trim + minúsculas (como no cadastro). Telefone: só dígitos.
     */
    public static function normalizeKey(mixed $key): mixed
    {
        if (! is_string($key)) {
            return $key;
        }

        return str_contains($key, '@')
            ? strtolower(trim($key))
            : (string) preg_replace('/\D+/', '', $key);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'max:64', 'uuid'],
            'to_user_id' => ['required_without:to_key', 'prohibits:to_key', 'integer', 'exists:users,id', Rule::notIn([$this->user()?->id])],
            // Só o formato é validado aqui; a existência é resolvida no service com resposta genérica.
            'to_key' => [
                'required_without:to_user_id',
                'string',
                'max:255',
                str_contains((string) $this->string('to_key'), '@') ? 'email:rfc' : 'regex:/^\d{10,13}$/',
                Rule::notIn(array_filter([$this->user()?->email, $this->user()?->phone])),
            ],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:100000000'],
            'description' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'to_key.not_in' => 'Não é possível transferir para a própria chave.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'idempotency_key' => 'Idempotency-Key',
            'to_key' => 'chave de destino',
        ];
    }

    public function toDto(): TransferDTO
    {
        return TransferDTO::fromRequest($this);
    }
}
