<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Models\CancelReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Cancel an order (admin only): a reason from the active list, and an
 * optional note.
 */
class CancelOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can(Permission::OrdersCancel->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cancel_reason_id' => ['required', 'integer', Rule::exists(CancelReason::class, 'id')->where('is_active', true)],
            'cancel_note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    public function reasonId(): int
    {
        return $this->integer('cancel_reason_id');
    }

    public function note(): ?string
    {
        return $this->filled('cancel_note') ? (string) $this->validated('cancel_note') : null;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('cancel_note'))) {
            $this->merge(['cancel_note' => trim($this->input('cancel_note'))]);
        }
    }
}
