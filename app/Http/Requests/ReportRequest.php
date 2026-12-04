<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The period of a report (SRS §4.6, screen 11), admin only. from/to are work
 * days (a day starts at work_day_start, 06:00), not calendar days; a missing
 * bound leaves the period open on that side.
 */
class ReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can(Permission::ReportsView->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'captain_id' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function from(): ?string
    {
        $from = $this->validated('from');

        return is_string($from) ? $from : null;
    }

    public function to(): ?string
    {
        $to = $this->validated('to');

        return is_string($to) ? $to : null;
    }

    public function captainId(): ?int
    {
        return $this->has('captain_id') ? $this->integer('captain_id') : null;
    }
}
