<?php

namespace App\Http\Requests;

use App\Enums\DeliveryMethod;
use App\Enums\Permission;
use App\Models\Captain;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Rules\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new order (openapi: OrderCreateInput). The address must be a visible
 * address of the chosen customer.
 */
class StoreOrderRequest extends FormRequest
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
            'client_uuid' => ['required', 'uuid'],
            'customer_id' => ['required', 'integer', Rule::exists(Customer::class, 'id')],
            'address_id' => [
                'required', 'integer',
                Rule::exists(CustomerAddress::class, 'id')
                    ->where('customer_id', $this->integer('customer_id'))
                    ->where('is_hidden', false),
            ],
            'body' => ['required', 'string', 'max:2000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'fee' => ['sometimes', 'nullable', new MoneyAmount],
            'captain_id' => ['sometimes', 'nullable', 'integer', Rule::exists(Captain::class, 'id')],
            'confirm_busy' => ['sometimes', 'boolean'],
            'delivery_method' => ['sometimes', 'nullable', Rule::enum(DeliveryMethod::class)],
        ];
    }

    /**
     * @return array{client_uuid: string, customer_id: int, address_id: int, body: string, notes: string|null, fee: int|null, captain_id: int|null, confirm_busy: bool, delivery_method: string|null}
     */
    public function order(): array
    {
        return [
            'client_uuid' => strtolower((string) $this->validated('client_uuid')),
            'customer_id' => $this->integer('customer_id'),
            'address_id' => $this->integer('address_id'),
            'body' => (string) $this->validated('body'),
            'notes' => $this->filled('notes') ? (string) $this->validated('notes') : null,
            'fee' => $this->filled('fee') ? (int) $this->validated('fee') : null,
            'captain_id' => $this->filled('captain_id') ? $this->integer('captain_id') : null,
            'confirm_busy' => $this->boolean('confirm_busy'),
            'delivery_method' => $this->filled('delivery_method') ? (string) $this->validated('delivery_method') : null,
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['body', 'notes'] as $key) {
            if (is_string($this->input($key))) {
                $this->merge([$key => trim($this->input($key))]);
            }
        }
    }
}
