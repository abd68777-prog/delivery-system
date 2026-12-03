<?php

namespace App\Http\Requests;

use App\Enums\OrderStatus;
use App\Enums\Permission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters of the orders table (SRS §5.1 screen 04). from/to are work days
 * (a day starts at work_day_start, 06:00) on the order's creation time.
 */
class ListOrdersRequest extends FormRequest
{
    public const MODIFIED = ['fee', 'share', 'any'];

    public function authorize(): bool
    {
        return $this->user()->can(Permission::OrdersManage->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', 'array'],
            'status.*' => [Rule::enum(OrderStatus::class)],
            'captain_id' => ['sometimes', 'integer', 'min:1'],
            'customer_id' => ['sometimes', 'integer', 'min:1'],
            'number' => ['sometimes', 'integer', 'min:1'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'modified' => ['sometimes', Rule::in(self::MODIFIED)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ];
    }

    /**
     * @return list<string>
     */
    public function statuses(): array
    {
        /** @var list<string> $statuses */
        $statuses = array_values(array_unique((array) $this->validated('status', [])));

        return $statuses;
    }

    public function perPage(): int
    {
        return $this->integer('per_page', 25);
    }

    protected function prepareForValidation(): void
    {
        // ?status=NEW as well as ?status[]=NEW&status[]=CAPTAIN_WITH
        if (is_string($this->input('status'))) {
            $this->merge(['status' => [$this->input('status')]]);
        }
    }
}
