<?php

namespace App\Rules;

use App\Support\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An amount in new Syrian pounds: a whole number from 0, without fractions
 * (SRS §2.7). Stricter than Laravel's "integer" rule, which accepts true.
 */
class MoneyAmount implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $isWhole = is_int($value) || (is_string($value) && $value !== '' && ctype_digit($value));

        if (! $isWhole || (int) $value < 0 || (int) $value > Money::MAX || (is_string($value) && strlen($value) > 10)) {
            $fail('validation.money')->translate();
        }
    }
}
