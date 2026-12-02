<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Add or edit an address (openapi: AddressInput): free text, required, and an
 * optional label (home, work...).
 */
class AddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can(Permission::CustomersManage->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:500'],
            'label' => ['sometimes', 'nullable', 'string', 'max:50'],
        ];
    }

    /**
     * "text" is already the cancel reason's text in lang/ar/validation.php.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['text' => (string) __('validation.attributes.address_text')];
    }

    /**
     * @return array{text: string, label?: string|null}
     */
    public function address(): array
    {
        /** @var array{text: string, label?: string|null} $values */
        $values = $this->validated();

        return $values;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('text'))) {
            $this->merge(['text' => trim($this->input('text'))]);
        }

        if (is_string($this->input('label'))) {
            $this->merge(['label' => preg_replace('/\s+/u', ' ', trim($this->input('label'))) ?: null]);
        }
    }
}
