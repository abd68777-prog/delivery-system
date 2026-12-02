<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Rules\SyrianMobile;
use App\Support\PhoneNormalizer;
use Illuminate\Foundation\Http\FormRequest;

/**
 * First step of a new order: find the customer by mobile, in any form.
 */
class LookupCustomerRequest extends FormRequest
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
            'mobile' => ['required', 'string', 'max:30', new SyrianMobile],
        ];
    }

    /** "09…" */
    public function mobile(): string
    {
        return (string) PhoneNormalizer::normalize((string) $this->validated('mobile'));
    }
}
