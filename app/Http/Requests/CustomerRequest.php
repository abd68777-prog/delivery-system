<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Rules\SyrianMobile;
use App\Support\PhoneNormalizer;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Add or edit a customer (openapi: CustomerInput). The name is required, even
 * a nickname; the mobile may be in any form and is saved as "09…".
 */
class CustomerRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:100'],
            'mobile' => ['required', 'string', 'max:30', new SyrianMobile],
        ];
    }

    /**
     * @return array{name: string, mobile: string}
     */
    public function customer(): array
    {
        /** @var array{name: string, mobile: string} $values */
        $values = $this->validated();

        return [
            'name' => $values['name'],
            'mobile' => (string) PhoneNormalizer::normalize($values['mobile']),
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => preg_replace('/\s+/u', ' ', trim($this->input('name')))]);
        }
    }
}
