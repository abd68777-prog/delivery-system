<?php

namespace App\Support;

/**
 * Hides Syrian mobile numbers in free text (error messages sent outside the
 * server): "Duplicate entry '0944123456'" -> "Duplicate entry '[phone]'".
 * Every form PhoneNormalizer accepts: 09.., +963 9.., 00963 9.., 963 9..
 */
class PhoneMasker
{
    private const PATTERN = '/(?<!\d)(?:(?:\+|00)?963[\s\-]?0?|0)9\d{2}[\s\-]?\d{3}[\s\-]?\d{3}(?!\d)/';

    public static function mask(string $text): string
    {
        return (string) preg_replace(self::PATTERN, '[phone]', PhoneNormalizer::westernDigits($text));
    }
}
