<?php

namespace App\Http\Requests;

use App\Enums\OfficeShareMode;
use App\Enums\Permission;
use App\Rules\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Edit the operational settings (SRS §4.7, openapi: SettingsInput). Every key
 * is optional; only the keys sent are changed. The logo has its own endpoint.
 */
class UpdateSettingsRequest extends FormRequest
{
    private const INTEGERS = ['default_fee', 'default_office_share', 'office_share_percent', 'max_open_orders_per_captain', 'waiting_alert_minutes', 'late_alert_minutes'];

    private const BOOLEANS = ['invoice_show_old_currency', 'alert_sound_enabled'];

    public function authorize(): bool
    {
        return $this->user()->can(Permission::SettingsManage->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'office_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'office_phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'default_fee' => ['sometimes', 'required', new MoneyAmount],
            'default_office_share' => ['sometimes', 'required', new MoneyAmount],
            'office_share_mode' => ['sometimes', 'required', Rule::enum(OfficeShareMode::class)],
            'office_share_percent' => ['sometimes', 'required', 'integer', 'between:0,100'],
            'max_open_orders_per_captain' => ['sometimes', 'required', 'integer', 'between:1,5'],
            'work_day_start' => ['sometimes', 'required', 'date_format:H:i'],
            'invoice_show_old_currency' => ['sometimes', 'required', 'boolean'],
            'alert_sound_enabled' => ['sometimes', 'required', 'boolean'],
            'waiting_alert_minutes' => ['sometimes', 'required', 'integer', 'between:1,1440'],
            'late_alert_minutes' => ['sometimes', 'required', 'integer', 'between:1,1440'],
        ];
    }

    /**
     * The validated values with their stored types (int, bool, string|null).
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        $values = $this->validated();

        foreach ($values as $key => $value) {
            $values[$key] = match (true) {
                in_array($key, self::INTEGERS, true) => (int) $value,
                in_array($key, self::BOOLEANS, true) => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                default => $value,
            };
        }

        return $values;
    }

    protected function prepareForValidation(): void
    {
        foreach (['office_name', 'office_phone'] as $key) {
            if (is_string($this->input($key))) {
                $this->merge([$key => trim($this->input($key)) ?: null]);
            }
        }
    }
}
