<?php

namespace App\Http\Requests;

use App\Enums\DeliveryMethod;
use App\Enums\Permission;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Rules\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Edit an order (openapi: OrderUpdateInput). Only the sent fields change.
 * The new address must be a visible address of the order's customer.
 */
class UpdateOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user->can(Permission::OrdersManage->value)
            && (! $this->has('fee') || $user->can(Permission::OrdersEditFee->value));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Order $order */
        $order = $this->route('order');

        return [
            'updated_at' => ['required', 'date'],
            'body' => ['sometimes', 'required', 'string', 'max:2000'],
            'address_id' => [
                'sometimes', 'required', 'integer',
                Rule::exists(CustomerAddress::class, 'id')
                    ->where('customer_id', $order->customer_id)
                    ->where('is_hidden', false),
            ],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'fee' => ['sometimes', 'required', new MoneyAmount],
            'delivery_method' => ['sometimes', 'required', Rule::enum(DeliveryMethod::class)],
        ];
    }

    /**
     * The sent fields only.
     *
     * @return array{body?: string, address_id?: int, notes?: string|null, fee?: int, delivery_method?: string}
     */
    public function changes(): array
    {
        $changes = [];

        if ($this->has('body')) {
            $changes['body'] = (string) $this->validated('body');
        }

        if ($this->has('address_id')) {
            $changes['address_id'] = $this->integer('address_id');
        }

        if ($this->has('notes')) {
            $changes['notes'] = $this->filled('notes') ? (string) $this->validated('notes') : null;
        }

        if ($this->has('fee')) {
            $changes['fee'] = (int) $this->validated('fee');
        }

        if ($this->has('delivery_method')) {
            $changes['delivery_method'] = (string) $this->validated('delivery_method');
        }

        return $changes;
    }

    public function clientUpdatedAt(): string
    {
        return (string) $this->validated('updated_at');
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
