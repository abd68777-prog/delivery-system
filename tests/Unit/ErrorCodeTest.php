<?php

namespace Tests\Unit;

use App\Enums\ErrorCode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ErrorCodeTest extends TestCase
{
    #[Test]
    public function every_error_code_has_an_arabic_message(): void
    {
        foreach (ErrorCode::cases() as $code) {
            $key = "errors.{$code->value}";

            $this->assertTrue(trans()->has($key, 'ar', false), "Missing lang/ar/errors.php entry for {$code->value}");
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', __($key), "{$code->value} message is not Arabic");
        }
    }

    #[Test]
    public function every_message_in_the_lang_file_belongs_to_a_code(): void
    {
        $codes = array_map(fn (ErrorCode $c) => $c->value, ErrorCode::cases());

        $this->assertSame([], array_values(array_diff(array_keys(trans('errors', [], 'ar')), $codes)));
    }

    #[Test]
    public function the_codes_match_the_openapi_contract(): void
    {
        $yaml = file_get_contents(base_path('docs/openapi.yaml'));

        preg_match('/^    ErrorCode:\n.*?^      enum:\n((?:        - [A-Z_]+\n)+)/ms', $yaml, $m);
        $this->assertNotEmpty($m, 'ErrorCode enum not found in docs/openapi.yaml');

        preg_match_all('/- ([A-Z_]+)/', $m[1], $listed);

        $this->assertEqualsCanonicalizing(
            $listed[1],
            array_map(fn (ErrorCode $c) => $c->value, ErrorCode::cases()),
        );
    }

    #[Test]
    public function business_rejections_are_409(): void
    {
        $this->assertSame(409, ErrorCode::CaptainLimitReached->status());
        $this->assertSame(409, ErrorCode::ShareGreaterThanFee->status());
        $this->assertSame(422, ErrorCode::ValidationFailed->status());
        $this->assertSame(403, ErrorCode::AccountInactive->status());
        $this->assertSame(404, ErrorCode::CustomerNotFound->status());
    }
}
