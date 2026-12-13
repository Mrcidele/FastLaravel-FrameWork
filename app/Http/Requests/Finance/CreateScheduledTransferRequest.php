<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\DTOs\Finance\CreateScheduledTransferDTO;
use App\Enums\Finance\TransferRecurrence;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreateScheduledTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $recurrence = $this->input('recurrence');
        if (is_string($recurrence)) {
            $this->merge(['recurrence' => strtolower(trim($recurrence))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'to_user_id' => ['required', 'integer', 'exists:users,id', Rule::notIn([$this->user()?->id])],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:100000000'],
            'recurrence' => ['required', 'string', 'max:20', Rule::enum(TransferRecurrence::class)],
            'next_run_at' => ['required', 'string', 'max:40', 'date', 'after:now'],
        ];
    }

    public function toDto(): CreateScheduledTransferDTO
    {
        return CreateScheduledTransferDTO::fromRequest($this);
    }
}
