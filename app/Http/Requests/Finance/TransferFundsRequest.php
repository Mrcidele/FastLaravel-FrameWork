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

        $this->merge([
            // Sempre do header: um "idempotency_key" enviado no corpo é sobrescrito.
            'idempotency_key' => $this->header('Idempotency-Key'),
            'description' => is_string($description) ? trim($description) : $description,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'max:64', 'uuid'],
            'to_user_id' => ['required', 'integer', 'exists:users,id', Rule::notIn([$this->user()?->id])],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:100000000'],
            'description' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'idempotency_key' => 'Idempotency-Key',
        ];
    }

    public function toDto(): TransferDTO
    {
        return TransferDTO::fromRequest($this);
    }
}
