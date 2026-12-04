<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Models\Area;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add or edit an area (openapi: AreaInput). The same name cannot be used
 * twice, so the picker and the statistics never show two identical areas.
 */
class AreaRequest extends FormRequest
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
        $area = $this->route('area');

        return [
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique(Area::class, 'name')->ignore($area instanceof Area ? $area->id : null),
            ],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ];
    }

    /**
     * "name" is a person's name elsewhere in lang/ar/validation.php.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['name' => (string) __('validation.attributes.area_name')];
    }

    /**
     * @return array{name: string, is_active?: bool}
     */
    public function area(): array
    {
        /** @var array{name: string, is_active?: mixed} $values */
        $values = $this->validated();

        if (array_key_exists('is_active', $values)) {
            $values['is_active'] = filter_var($values['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        return $values;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => preg_replace('/\s+/u', ' ', trim($this->input('name')))]);
        }
    }
}
