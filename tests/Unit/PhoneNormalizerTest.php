<?php

namespace Tests\Unit;

use App\Support\PhoneNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class PhoneNormalizerTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function validMobiles(): array
    {
        return [
            'local' => ['0944123456', '0944123456'],
            '+963 with spaces' => ['+963 944 123 456', '0944123456'],
            '+963 without spaces' => ['+963944123456', '0944123456'],
            '00963' => ['00963944123456', '0944123456'],
            '963 prefix' => ['963944123456', '0944123456'],
            'no leading zero' => ['944123456', '0944123456'],
            'dashes' => ['0944-123-456', '0944123456'],
            'parentheses and dots' => ['(0944) 123.456', '0944123456'],
            'surrounding spaces' => ['  0944 123 456  ', '0944123456'],
            '+963 then a zero' => ['+963 0944 123 456', '0944123456'],
            'Arabic-Indic digits' => ["\u{0660}\u{0669}\u{0664}\u{0664}\u{0661}\u{0662}\u{0663}\u{0664}\u{0665}\u{0666}", '0944123456'],
            'Persian digits' => ["\u{06F0}\u{06F9}\u{06F4}\u{06F4}\u{06F1}\u{06F2}\u{06F3}\u{06F4}\u{06F5}\u{06F6}", '0944123456'],
            '096 prefix without zero, not a country code' => ['963123456', '0963123456'],
            '0963 local' => ['0963123456', '0963123456'],
            '+963 with 096 prefix' => ['+963963123456', '0963123456'],
        ];
    }

    #[Test]
    #[DataProvider('validMobiles')]
    public function it_normalizes_every_accepted_form_to_09(string $input, string $expected): void
    {
        $this->assertSame($expected, PhoneNormalizer::normalize($input));
        $this->assertTrue(PhoneNormalizer::isValid($input));
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function invalidMobiles(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'spaces only' => ['   '],
            'letters' => ['09abc12345'],
            'landline' => ['0112233445'],
            'too short' => ['094412345'],
            'too long' => ['09441234567'],
            'another country' => ['+962791234567'],
            'another country with 00' => ['00962791234567'],
            'plus with a local number' => ['+0944123456'],
        ];
    }

    #[Test]
    #[DataProvider('invalidMobiles')]
    public function it_rejects_invalid_numbers(?string $input): void
    {
        $this->assertNull(PhoneNormalizer::normalize($input));
        $this->assertFalse(PhoneNormalizer::isValid($input));
    }

    #[Test]
    public function it_builds_the_whatsapp_number_and_link(): void
    {
        $this->assertSame('963944123456', PhoneNormalizer::toWhatsApp('0944123456'));
        $this->assertSame('https://wa.me/963944123456', PhoneNormalizer::whatsappUrl('0944123456'));
        $this->assertSame(
            'https://wa.me/963944123456?text=%D8%B7%D9%84%D8%A8%20%231024',
            PhoneNormalizer::whatsappUrl('0944123456', "\u{0637}\u{0644}\u{0628} #1024"),
        );
    }
}
