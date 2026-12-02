<?php

namespace App\Rules;

use App\Support\PhoneNormalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A Syrian mobile in any accepted form (+963, 00963, 963, 09...).
 * Form requests normalize the value with PhoneNormalizer before saving.
 */
class SyrianMobile implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! PhoneNormalizer::isValid($value)) {
            $fail('validation.syrian_mobile')->translate();
        }
    }
}
