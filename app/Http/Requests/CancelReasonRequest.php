<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Models\CancelReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add or edit a cancellation reason (openapi: CancelReasonInput). The same
 * text cannot be used twice, so the picker never shows two identical reasons.
 */
class CancelReasonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can(Permission::SettingsManage->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $reason = $this->route('reason');

        return [
            'text' => [
                'required', 'string', 'max:100',
                Rule::unique(CancelReason::class, 'text')->ignore($reason instanceof CancelReason ? $reason->id : null),
            ],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ];
    }

    /**
     * @return array{text: string, is_active?: bool}
     */
    public function reason(): array
    {
        /** @var array{text: string, is_active?: mixed} $values */
        $values = $this->validated();

        if (array_key_exists('is_active', $values)) {
            $values['is_active'] = filter_var($values['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        return $values;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('text'))) {
            $this->merge(['text' => preg_replace('/\s+/u', ' ', trim($this->input('text')))]);
        }
    }
}
