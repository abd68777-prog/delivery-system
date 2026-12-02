<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function users_hold_who_may_sign_in_with_clerk_and_no_passwords(): void
    {
        $this->assertSame(
            ['id', 'clerk_id', 'name', 'email', 'role', 'is_active', 'created_at', 'updated_at'],
            Schema::getColumnListing('users'),
        );

        $this->assertTrue($this->hasUniqueIndex('users', ['email']));
        $this->assertTrue($this->hasUniqueIndex('users', ['clerk_id']));
        $this->assertFalse(Schema::hasTable('personal_access_tokens'));
        $this->assertFalse(Schema::hasTable('password_reset_tokens'));
    }

    #[Test]
    public function settings_have_a_unique_key_a_value_and_who_changed_them(): void
    {
        $this->assertTrue(Schema::hasColumns('settings', ['key', 'value', 'updated_by', 'updated_at']));
        $this->assertTrue($this->hasUniqueIndex('settings', ['key']));
    }

    #[Test]
    public function the_activity_log_is_append_only_and_indexed_for_its_filters(): void
    {
        $this->assertTrue(Schema::hasColumns('activity_logs', [
            'entity_type', 'entity_id', 'order_number', 'event', 'before', 'after', 'user_id', 'created_at',
        ]));
        $this->assertFalse(Schema::hasColumn('activity_logs', 'updated_at'));

        foreach ([['entity_type', 'entity_id'], ['user_id'], ['created_at'], ['order_number']] as $columns) {
            $this->assertTrue($this->hasIndex('activity_logs', $columns), 'Missing index on '.implode(', ', $columns));
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function hasIndex(string $table, array $columns): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn (array $index) => $index['columns'] === $columns);
    }

    /**
     * @param  list<string>  $columns
     */
    private function hasUniqueIndex(string $table, array $columns): bool
    {
        return collect(Schema::getIndexes($table))
            ->contains(fn (array $index) => $index['columns'] === $columns && $index['unique']);
    }
}
