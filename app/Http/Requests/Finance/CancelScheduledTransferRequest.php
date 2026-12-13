<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\DTOs\Finance\CancelScheduledTransferDTO;
use Illuminate\Foundation\Http\FormRequest;

final class CancelScheduledTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        // A posse é verificada pela ScheduledTransferPolicy no service, com a linha travada.
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        // Sempre da rota: um "schedule_id" no corpo é sobrescrito.
        $this->merge(['schedule_id' => $this->route('scheduleId')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'schedule_id' => ['required', 'string', 'uuid'],
        ];
    }

    public function toDto(): CancelScheduledTransferDTO
    {
        return CancelScheduledTransferDTO::fromRequest($this);
    }
}
