<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\DTOs\Finance\ListScheduledTransfersDTO;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;

final class ListScheduledTransfersRequest extends FormRequest
{
    public function authorize(): bool
    {
        // O escopo é sempre o usuário autenticado.
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cursor' => ['sometimes', 'nullable', 'string', 'max:256', self::validCursor(...)],
        ];
    }

    /**
     * Cursor forjado (sem "id" UUID) quebraria a query em vez de virar 422.
     */
    private static function validCursor(string $attribute, mixed $value, Closure $fail): void
    {
        $parameters = (is_string($value) ? Cursor::fromEncoded($value) : null)?->toArray() ?? [];
        $id = $parameters['id'] ?? null;

        if (! is_string($id) || ! Str::isUuid($id) || ! is_bool($parameters['_pointsToNextItems'] ?? null)) {
            $fail('O cursor informado é inválido.');
        }
    }

    public function toDto(): ListScheduledTransfersDTO
    {
        return ListScheduledTransfersDTO::fromRequest($this);
    }
}
