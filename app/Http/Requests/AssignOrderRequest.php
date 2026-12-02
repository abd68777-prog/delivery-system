<?php

namespace App\Http\Requests;

use App\Enums\DeliveryMethod;
use App\Enums\Permission;
use App\Models\Captain;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Assign or reassign (openapi: AssignInput).
 */
class AssignOrderRequest extends FormRequest
{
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
            'captain_id' => ['required', 'integer', Rule::exists(Captain::class, 'id')],
            'confirm_busy' => ['sometimes', 'boolean'],
            'delivery_method' => ['sometimes', 'nullable', Rule::enum(DeliveryMethod::class)],
        ];
    }

    public function captainId(): int
    {
        return $this->integer('captain_id');
    }

    public function confirmBusy(): bool
    {
        return $this->boolean('confirm_busy');
    }

    public function deliveryMethod(): ?string
    {
        return $this->filled('delivery_method') ? (string) $this->validated('delivery_method') : null;
    }
}
