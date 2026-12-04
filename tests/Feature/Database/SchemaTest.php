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

    #[Test]
    public function customer_and_captain_mobiles_are_unique(): void
    {
        $this->assertTrue($this->hasUniqueIndex('customers', ['mobile']));
        $this->assertTrue($this->hasUniqueIndex('captains', ['mobile']));
    }

    #[Test]
    public function customers_and_captains_have_an_empty_user_id_for_the_apps_later(): void
    {
        foreach (['customers', 'captains'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'user_id'));
            $this->assertTrue($this->hasUniqueIndex($table, ['user_id']), "{$table}.user_id should be unique");
        }
    }

    #[Test]
    public function the_address_picker_is_indexed(): void
    {
        $this->assertTrue(Schema::hasColumns('customer_addresses', ['customer_id', 'label', 'text', 'is_hidden', 'last_used_at']));
        $this->assertTrue($this->hasIndex('customer_addresses', ['customer_id', 'is_hidden', 'last_used_at']));
    }

    #[Test]
    public function captains_do_not_store_their_status_or_open_orders_count(): void
    {
        $this->assertTrue(Schema::hasColumns('captains', ['name', 'mobile', 'notes', 'is_active', 'last_freed_at']));

        foreach (['status', 'open_orders', 'open_orders_count'] as $column) {
            $this->assertFalse(Schema::hasColumn('captains', $column), "captains.{$column} must be computed, not stored");
        }
    }

    #[Test]
    public function a_captain_has_one_absence_per_work_day(): void
    {
        $this->assertTrue(Schema::hasColumns('captain_absences', ['captain_id', 'work_day', 'note', 'recorded_by', 'returned_at']));
        $this->assertTrue($this->hasUniqueIndex('captain_absences', ['captain_id', 'work_day']));
    }

    #[Test]
    public function orders_are_indexed_for_the_queue_lists_and_customer_profile(): void
    {
        $this->assertTrue($this->hasUniqueIndex('orders', ['number']));
        $this->assertTrue($this->hasUniqueIndex('orders', ['client_uuid']));
        $this->assertTrue($this->hasUniqueIndex('captain_payments', ['client_uuid']));
        $this->assertTrue($this->hasIndex('orders', ['status', 'captain_id', 'office_share']));
        $this->assertTrue($this->hasIndex('orders', ['created_at']));
        $this->assertTrue($this->hasIndex('orders', ['customer_id']));
    }

    #[Test]
    public function orders_keep_a_copy_of_the_customer_and_address(): void
    {
        $this->assertTrue(Schema::hasColumns('orders', [
            'customer_id', 'address_id', 'customer_name', 'customer_mobile', 'address_text',
            'body', 'notes', 'fee', 'office_share', 'fee_modified', 'share_modified',
            'captain_id', 'status', 'delivery_method', 'cancel_reason_id', 'cancel_note',
            'assigned_at', 'queued_at', 'closed_at', 'locked_by_payment_id', 'created_by',
        ]));
    }

    #[Test]
    public function amounts_are_unsigned_integers(): void
    {
        foreach (['orders' => ['fee', 'office_share'], 'captain_payments' => ['amount']] as $table => $columns) {
            foreach ($columns as $column) {
                $type = collect(Schema::getColumns($table))->firstWhere('name', $column)['type'];

                $this->assertSame('int unsigned', $type, "{$table}.{$column} must be an unsigned int");
            }
        }
    }

    #[Test]
    public function no_table_stores_a_balance(): void
    {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertStringNotContainsString('balance', $column, "{$table}.{$column}: the balance is computed, never stored");
            }
        }
    }

    #[Test]
    public function payments_are_cancelled_not_deleted_and_prints_are_append_only(): void
    {
        $this->assertTrue(Schema::hasColumns('captain_payments', [
            'captain_id', 'amount', 'received_by', 'note', 'is_cancelled', 'cancel_reason', 'cancelled_by', 'cancelled_at',
        ]));
        $this->assertTrue(Schema::hasColumns('cancel_reasons', ['text', 'is_active']));
        $this->assertTrue(Schema::hasColumns('invoice_prints', ['order_id', 'type', 'user_id', 'created_at']));
        $this->assertFalse(Schema::hasColumn('invoice_prints', 'updated_at'));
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
