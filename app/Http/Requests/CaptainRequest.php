<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Rules\SyrianMobile;
use App\Support\PhoneNormalizer;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Add or edit a captain (openapi: CaptainInput), admin only. The mobile is
 * also the captain's WhatsApp; it is saved as "09…" and is unique.
 */
class CaptainRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can(Permission::CaptainsManage->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'mobile' => ['required', 'string', 'max:30', new SyrianMobile],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array{name: string, mobile: string, notes?: string|null}
     */
    public function captain(): array
    {
        /** @var array{name: string, mobile: string, notes?: string|null} $values */
        $values = $this->validated();
        $values['mobile'] = (string) PhoneNormalizer::normalize($values['mobile']);

        return $values;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => preg_replace('/\s+/u', ' ', trim($this->input('name')))]);
        }

        if (is_string($this->input('notes'))) {
            $this->merge(['notes' => trim($this->input('notes')) ?: null]);
        }
    }
}
