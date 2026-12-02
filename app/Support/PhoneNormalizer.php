<?php

namespace App\Support;

/**
 * Syrian mobile numbers (SRS §2.1): every accepted form is stored as "09xxxxxxxx".
 *
 *     +963 944 123 456 / 00963944123456 / 963944123456 / 944123456 / 0944-123-456
 *     -> 0944123456
 */
class PhoneNormalizer
{
    private const PATTERN = '/^09\d{8}$/';

    /**
     * The normalized mobile, or null when it is not a valid Syrian mobile.
     */
    public static function normalize(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }

        $digits = self::westernDigits(trim($input));
        $hasPlus = str_starts_with($digits, '+');

        // Spaces, dashes, dots, parentheses and a leading "+".
        $digits = (string) preg_replace('/[\s\-\.\(\)\x{200E}\x{200F}+]/u', '', $digits);

        if ($digits === '' || ! ctype_digit($digits)) {
            return null;
        }

        $national = self::withoutCountryCode($digits);

        if ($national === null) {
            if ($hasPlus) {
                return null; // another country code
            }

            $national = $digits;
        }

        // "944123456" (no leading zero) -> "0944123456"
        if (strlen($national) === 9 && str_starts_with($national, '9')) {
            $national = '0'.$national;
        }

        return preg_match(self::PATTERN, $national) === 1 ? $national : null;
    }

    public static function isValid(?string $input): bool
    {
        return self::normalize($input) !== null;
    }

    /**
     * "0944123456" -> "963944123456" (international form used by wa.me).
     */
    public static function toWhatsApp(string $mobile): string
    {
        $normalized = self::normalize($mobile) ?? $mobile;

        return '963'.substr($normalized, 1);
    }

    /**
     * A link that opens a WhatsApp chat, optionally with a ready line of text.
     */
    public static function whatsappUrl(string $mobile, ?string $text = null): string
    {
        $url = 'https://wa.me/'.self::toWhatsApp($mobile);

        return $text === null || $text === '' ? $url : $url.'?text='.rawurlencode($text);
    }

    /**
     * Strip "00963" / "963" only when what is left has the length of a mobile
     * ("944123456" or "0944123456"), so a local "963123456" (= 0963123456)
     * is not mistaken for a country code.
     */
    private static function withoutCountryCode(string $digits): ?string
    {
        foreach (['00963', '963'] as $prefix) {
            if (str_starts_with($digits, $prefix)) {
                $rest = substr($digits, strlen($prefix));

                if (strlen($rest) === 9 || (strlen($rest) === 10 && str_starts_with($rest, '0'))) {
                    return $rest;
                }
            }
        }

        return null;
    }

    /**
     * Arabic-Indic and Persian digits -> 0-9.
     */
    private static function westernDigits(string $value): string
    {
        return strtr($value, [
            "\u{0660}" => '0', "\u{0661}" => '1', "\u{0662}" => '2', "\u{0663}" => '3', "\u{0664}" => '4',
            "\u{0665}" => '5', "\u{0666}" => '6', "\u{0667}" => '7', "\u{0668}" => '8', "\u{0669}" => '9',
            "\u{06F0}" => '0', "\u{06F1}" => '1', "\u{06F2}" => '2', "\u{06F3}" => '3', "\u{06F4}" => '4',
            "\u{06F5}" => '5', "\u{06F6}" => '6', "\u{06F7}" => '7', "\u{06F8}" => '8', "\u{06F9}" => '9',
        ]);
    }
}
