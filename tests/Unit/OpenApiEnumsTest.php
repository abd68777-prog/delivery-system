<?php

namespace Tests\Unit;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Enums\Permission;
use App\Enums\UserRole;
use BackedEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The PHP enums and the openapi.yaml contract must list the same values,
 * because the frontend generates its types from the contract.
 */
class OpenApiEnumsTest extends TestCase
{
    /**
     * @return array<string, array{string, class-string<BackedEnum>}>
     */
    public static function enums(): array
    {
        return [
            'ActivityEvent' => ['ActivityEvent', ActivityEvent::class],
            'EntityType' => ['EntityType', EntityType::class],
            'Role' => ['Role', UserRole::class],
            'Permission' => ['Permission', Permission::class],
        ];
    }

    /**
     * @param  class-string<BackedEnum>  $enum
     */
    #[Test]
    #[DataProvider('enums')]
    public function the_enum_matches_the_contract(string $schema, string $enum): void
    {
        $this->assertEqualsCanonicalizing(
            self::valuesInContract($schema),
            array_map(fn (BackedEnum $case) => $case->value, $enum::cases()),
        );
    }

    /**
     * @return list<string>
     */
    private static function valuesInContract(string $schema): array
    {
        $yaml = (string) file_get_contents(dirname(__DIR__, 2).'/docs/openapi.yaml');

        // Block form:  enum:\n  - a\n  - b
        if (preg_match('/^    '.$schema.':\n(?:(?!^    \S).)*?^      enum:\n((?:        - \S+\n)+)/ms', $yaml, $m)) {
            preg_match_all('/- (\S+)/', $m[1], $values);

            return $values[1];
        }

        // Inline form:  enum: [a, b]
        if (preg_match('/^    '.$schema.':\n(?:(?!^    \S).)*?^      enum: \[([^\]]+)\]/ms', $yaml, $m)) {
            return array_map('trim', explode(',', $m[1]));
        }

        self::fail("{$schema} enum not found in docs/openapi.yaml");
    }
}
