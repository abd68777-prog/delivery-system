<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Rules\MoneyAmount;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A payment handed by a captain (admin only, SRS §4.5). The amount is checked
 * against the balance by PaymentService, under the captain lock.
 */
class StorePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permission::AccountingManage->value) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'client_uuid' => ['required', 'uuid'],
            'amount' => ['required', new MoneyAmount, 'numeric', 'min:1'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    public function clientUuid(): string
    {
        return strtolower((string) $this->validated('client_uuid'));
    }

    public function amount(): int
    {
        return (int) $this->validated('amount');
    }

    public function note(): ?string
    {
        return $this->filled('note') ? (string) $this->validated('note') : null;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('note'))) {
            $this->merge(['note' => trim($this->input('note'))]);
        }
    }
}
