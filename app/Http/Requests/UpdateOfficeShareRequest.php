<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Rules\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The office share of one order (admin only).
 */
class UpdateOfficeShareRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can(Permission::OrdersEditShare->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'office_share' => ['required', new MoneyAmount],
            'updated_at' => ['required', 'date'],
        ];
    }

    public function officeShare(): int
    {
        return (int) $this->validated('office_share');
    }

    public function clientUpdatedAt(): string
    {
        return (string) $this->validated('updated_at');
    }
}
