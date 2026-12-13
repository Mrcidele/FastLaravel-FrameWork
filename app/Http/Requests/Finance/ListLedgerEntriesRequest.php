<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\DTOs\Finance\ListLedgerEntriesDTO;
use App\Enums\Finance\EntryType;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\Rule;

final class ListLedgerEntriesRequest extends FormRequest
{
    public function authorize(): bool
    {
        // O escopo é sempre a carteira do próprio usuário (resolvida pelo id autenticado).
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $type = $this->query('type');
        if (is_string($type)) {
            $this->merge(['type' => strtolower(trim($type))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['sometimes', 'nullable', 'string', 'max:10', Rule::enum(EntryType::class)],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:256', self::validCursor(...)],
        ];
    }

    /**
     * Cursor forjado (sem "id" inteiro) quebraria a query em vez de virar 422.
     */
    private static function validCursor(string $attribute, mixed $value, Closure $fail): void
    {
        $parameters = (is_string($value) ? Cursor::fromEncoded($value) : null)?->toArray() ?? [];

        if (! is_int($parameters['id'] ?? null) || ! is_bool($parameters['_pointsToNextItems'] ?? null)) {
            $fail('O cursor informado é inválido.');
        }
    }

    public function toDto(): ListLedgerEntriesDTO
    {
        return ListLedgerEntriesDTO::fromRequest($this);
    }
}
