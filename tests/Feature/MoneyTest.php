<?php

namespace Tests\Feature;

use App\Rules\MoneyAmount;
use App\Rules\SyrianMobile;
use App\Support\Money;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MoneyTest extends TestCase
{
    #[Test]
    public function the_old_currency_is_a_hundred_times_the_new(): void
    {
        $this->assertSame(10000, Money::oldCurrency(100));
        $this->assertSame(15000, Money::oldCurrency(150));
        $this->assertSame(0, Money::oldCurrency(0));
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function amounts(): array
    {
        return [
            'zero' => [0, true],
            'integer' => [150, true],
            'digit string' => ['150', true],
            'largest unsigned int' => [Money::MAX, true],
            'negative' => [-1, false],
            'fraction' => [150.5, false],
            'float with zero fraction' => [150.0, false],
            'string with fraction' => ['150.0', false],
            'string with spaces' => [' 150', false],
            'true' => [true, false],
            'too large' => [Money::MAX + 1, false],
            'letters' => ['abc', false],
        ];
    }

    #[Test]
    #[DataProvider('amounts')]
    public function the_money_rule_accepts_only_whole_non_negative_amounts(mixed $value, bool $valid): void
    {
        $validator = Validator::make(['fee' => $value], ['fee' => [new MoneyAmount]]);

        $this->assertSame($valid, $validator->passes());
    }

    #[Test]
    public function an_empty_amount_is_left_to_required(): void
    {
        // Like every non-implicit Laravel rule, empty values are skipped;
        // requests pair it with "required".
        $this->assertTrue(Validator::make(['fee' => ''], ['fee' => [new MoneyAmount]])->passes());
        $this->assertFalse(Validator::make(['fee' => ''], ['fee' => ['required', new MoneyAmount]])->passes());
    }

    #[Test]
    public function the_rules_have_arabic_messages(): void
    {
        $validator = Validator::make(
            ['fee' => 150.5, 'mobile' => '0112233445'],
            ['fee' => [new MoneyAmount], 'mobile' => [new SyrianMobile]],
            [],
            ['fee' => 'الأجرة', 'mobile' => 'رقم الموبايل'],
        );

        $this->assertSame('يجب أن يكون الأجرة مبلغاً صحيحاً بالليرة الجديدة، من صفر فما فوق وبلا كسور.', $validator->errors()->first('fee'));
        $this->assertStringContainsString('09xxxxxxxx', $validator->errors()->first('mobile'));
    }
}
