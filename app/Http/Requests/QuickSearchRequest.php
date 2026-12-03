<?php

namespace App\Http\Requests;

use App\Enums\Permission;
use App\Support\PhoneNormalizer;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The search bar on top of every screen (SRS §5.2): an order number or a
 * mobile number.
 */
class QuickSearchRequest extends FormRequest
{
    /** Order numbers up to this many digits; longer input is a mobile. */
    private const MAX_ORDER_NUMBER_DIGITS = 7;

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
            'q' => ['required', 'string', 'max:50'],
        ];
    }

    /**
     * The order number searched for, when q is a short number.
     */
    public function orderNumber(): ?int
    {
        $q = PhoneNormalizer::westernDigits(trim((string) $this->validated('q')));

        return ctype_digit($q) && strlen($q) <= self::MAX_ORDER_NUMBER_DIGITS && (int) $q > 0 ? (int) $q : null;
    }

    /**
     * The mobile searched for (normalized to 09…), when q is one.
     */
    public function mobile(): ?string
    {
        return PhoneNormalizer::normalize((string) $this->validated('q'));
    }
}
