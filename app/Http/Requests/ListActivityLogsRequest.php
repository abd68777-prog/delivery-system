<?php

namespace App\Http\Requests;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Enums\Permission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters of the activity log screen (SRS §4.8, screen 14). from/to are work
 * days (a day starts at work_day_start, 06:00), not calendar days.
 */
class ListActivityLogsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can(Permission::ActivityLogsView->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'order_number' => ['sometimes', 'integer', 'min:1'],
            'user_id' => ['sometimes', 'integer', 'min:1'],
            'entity_type' => ['sometimes', Rule::enum(EntityType::class)],
            'event' => ['sometimes', Rule::enum(ActivityEvent::class)],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ];
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 25);
    }
}
