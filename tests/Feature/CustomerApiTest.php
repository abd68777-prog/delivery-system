<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * Customers (SRS §2.1, §7, screens 06 and 07).
 */
class CustomerApiTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->staff = User::factory()->linked()->create();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function mobileForms(): array
    {
        return [
            'plus 963 with spaces' => ['+963 944 123 456'],
            '00963' => ['00963944123456'],
            'country code without plus' => ['963944123456'],
            'local' => ['0944123456'],
            'without the zero' => ['944123456'],
            'arabic digits' => ['٠٩٤٤١٢٣٤٥٦'],
        ];
    }

    #[Test]
    #[DataProvider('mobileForms')]
    public function lookup_finds_the_same_customer_from_any_mobile_form(string $mobile): void
    {
        $customer = Customer::factory()->create(['name' => 'أبو أحمد', 'mobile' => '0944123456']);

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/customers/lookup?'.http_build_query(['mobile' => $mobile]))
            ->assertOk()
            ->assertJsonPath('data.id', $customer->id)
            ->assertJsonPath('data.mobile', '0944123456');
    }

    #[Test]
    public function lookup_returns_the_visible_addresses_last_used_first(): void
    {
        $customer = Customer::factory()->create(['mobile' => '0944123456']);
        $old = CustomerAddress::factory()->for($customer)->usedAt('2026-11-01 10:00:00')->create(['label' => 'شغل']);
        $recent = CustomerAddress::factory()->for($customer)->usedAt('2026-12-01 10:00:00')->create(['label' => 'بيت']);
        $never = CustomerAddress::factory()->for($customer)->create();
        CustomerAddress::factory()->for($customer)->hidden()->usedAt('2026-12-02 10:00:00')->create();

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/customers/lookup?mobile=0944123456')
            ->assertOk()
            ->assertJsonPath('data.addresses.*.id', [$recent->id, $old->id, $never->id])
            ->assertJsonPath('data.addresses.0.label', 'بيت')
            ->assertJsonPath('data.addresses.0.last_used_at', '2026-12-01T10:00:00+03:00');
    }

    #[Test]
    public function lookup_of_a_new_mobile_is_404_with_the_normalized_mobile(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/customers/lookup?'.http_build_query(['mobile' => '+963 955 000 111']))
            ->assertNotFound()
            ->assertExactJson([
                'message' => 'لا يوجد زبون بهذا الرقم، أدخل اسمه لإضافته.',
                'code' => 'CUSTOMER_NOT_FOUND',
                'context' => ['normalized_mobile' => '0955000111'],
            ]);
    }

    #[Test]
    public function lookup_refuses_an_invalid_mobile(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/customers/lookup?mobile=12345')
            ->assertUnprocessable()
            ->assertJsonPath('errors.mobile.0', 'رقم الموبايل غير صحيح، أدخله بالشكل 09xxxxxxxx أو +963 9xxxxxxxx.');
    }

    #[Test]
    public function lookup_takes_under_a_second_among_50000_customers(): void
    {
        $now = now()->toDateTimeString();

        foreach (array_chunk(range(1, 50_000), 5_000) as $chunk) {
            DB::table('customers')->insert(array_map(fn (int $i) => [
                'name' => "زبون {$i}",
                'mobile' => sprintf('09%08d', $i),
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));
        }

        $this->actingAsClerkUser($this->staff)->getJson('/api/v1/customers/lookup?mobile=0900000001'); // warm up

        $started = hrtime(true);
        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/customers/lookup?'.http_build_query(['mobile' => '+963 900 042 424']))
            ->assertOk()
            ->assertJsonPath('data.name', 'زبون 42424');
        $milliseconds = (hrtime(true) - $started) / 1_000_000;

        $this->assertLessThan(1000, $milliseconds, "Lookup took {$milliseconds} ms");
    }

    #[Test]
    public function a_customer_is_added_with_a_normalized_mobile_and_logged(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->postJson('/api/v1/customers', ['name' => '  أبو   أحمد ', 'mobile' => '+963 944 123 456'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'أبو أحمد')
            ->assertJsonPath('data.mobile', '0944123456')
            ->assertJsonPath('data.orders_count', 0)
            ->assertJsonPath('data.addresses', []);

        $log = ActivityLog::query()->sole();
        $this->assertSame(EntityType::Customer, $log->entity_type);
        $this->assertSame(ActivityEvent::Created, $log->event);
        $this->assertSame($this->staff->id, $log->user_id);
        $this->assertSame('0944123456', $log->after['mobile'] ?? null);
    }

    #[Test]
    public function the_name_is_required_even_as_a_nickname(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->postJson('/api/v1/customers', ['name' => '   ', 'mobile' => '0944123456'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'حقل الاسم مطلوب.');

        $this->assertSame(0, Customer::query()->count());
    }

    #[Test]
    public function a_taken_mobile_is_refused_with_the_owners_name(): void
    {
        $owner = Customer::factory()->create(['name' => 'أبو أحمد', 'mobile' => '0944123456']);

        $this->actingAsClerkUser($this->staff)
            ->postJson('/api/v1/customers', ['name' => 'زبون جديد', 'mobile' => '00963944123456'])
            ->assertConflict()
            ->assertExactJson([
                'message' => 'هذا الرقم مسجّل للزبون «أبو أحمد».',
                'code' => 'MOBILE_TAKEN',
                'context' => ['customer_id' => $owner->id],
            ]);

        $this->assertSame(1, Customer::query()->count());
        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function editing_changes_name_and_mobile_and_logs_only_the_changes(): void
    {
        $customer = Customer::factory()->create(['name' => 'أبو أحمد', 'mobile' => '0944123456']);

        $this->actingAsClerkUser($this->staff)
            ->putJson("/api/v1/customers/{$customer->id}", ['name' => 'أبو أحمد', 'mobile' => '+963 955 111 222'])
            ->assertOk()
            ->assertJsonPath('data.mobile', '0955111222');

        $log = ActivityLog::query()->sole();
        $this->assertSame(ActivityEvent::Updated, $log->event);
        $this->assertSame(['mobile' => '0944123456'], $log->before);
        $this->assertSame(['mobile' => '0955111222'], $log->after);
    }

    #[Test]
    public function editing_keeps_the_own_mobile_but_refuses_another_customers(): void
    {
        $customer = Customer::factory()->create(['mobile' => '0944123456']);
        $other = Customer::factory()->create(['name' => 'أم سامر', 'mobile' => '0955111222']);

        $this->actingAsClerkUser($this->staff)
            ->putJson("/api/v1/customers/{$customer->id}", ['name' => 'اسم جديد', 'mobile' => '0944123456'])
            ->assertOk();

        $this->actingAsClerkUser($this->staff)
            ->putJson("/api/v1/customers/{$customer->id}", ['name' => 'اسم جديد', 'mobile' => '0955111222'])
            ->assertConflict()
            ->assertJsonPath('code', 'MOBILE_TAKEN')
            ->assertJsonPath('context.customer_id', $other->id);
    }

    #[Test]
    public function editing_does_not_change_old_orders(): void
    {
        $customer = Customer::factory()->create(['name' => 'أبو أحمد', 'mobile' => '0944123456']);
        $address = CustomerAddress::factory()->for($customer)->create(['text' => 'المزة']);
        DB::table('orders')->insert([
            'number' => 1, 'customer_id' => $customer->id, 'address_id' => $address->id,
            'customer_name' => 'أبو أحمد', 'customer_mobile' => '0944123456', 'address_text' => 'المزة',
            'body' => 'طلب', 'fee' => 150, 'status' => 'DELIVERED', 'created_by' => $this->staff->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsClerkUser($this->staff)
            ->putJson("/api/v1/customers/{$customer->id}", ['name' => 'أحمد الجديد', 'mobile' => '0955111222'])
            ->assertOk()
            ->assertJsonPath('data.orders_count', 1);

        $order = DB::table('orders')->sole();
        $this->assertSame('أبو أحمد', $order->customer_name);
        $this->assertSame('0944123456', $order->customer_mobile);
    }

    #[Test]
    public function the_file_shows_the_addresses_and_hidden_ones_on_request(): void
    {
        $customer = Customer::factory()->create();
        CustomerAddress::factory()->for($customer)->create();
        CustomerAddress::factory()->for($customer)->hidden()->create();

        $this->actingAsClerkUser($this->staff)
            ->getJson("/api/v1/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.addresses');

        $this->actingAsClerkUser($this->staff)
            ->getJson("/api/v1/customers/{$customer->id}?include_hidden_addresses=1")
            ->assertOk()
            ->assertJsonCount(2, 'data.addresses');

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/customers/999999')
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    }

    #[Test]
    public function the_list_searches_by_part_of_the_name_or_the_mobile(): void
    {
        $ahmad = Customer::factory()->create(['name' => 'أبو أحمد', 'mobile' => '0944123456']);
        $samer = Customer::factory()->create(['name' => 'أم سامر', 'mobile' => '0955111222']);

        $search = fn (string $q) => $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/customers?'.http_build_query(['q' => $q]))
            ->assertOk()
            ->json('data.*.id');

        $this->assertSame([$ahmad->id], $search('أحمد'));
        $this->assertSame([$samer->id], $search('111'));
        $this->assertSame([$samer->id], $search('+963 955'));
        $this->assertSame([$ahmad->id], $search('00963944123456'));
        $this->assertSame([$samer->id, $ahmad->id], $search('أ')); // newest first
        $this->assertSame([], $search('100%'));
    }

    #[Test]
    public function the_list_is_paginated(): void
    {
        Customer::factory()->count(3)->create();

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/customers?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 2, 'total' => 3, 'last_page' => 2])
            ->assertJsonMissingPath('data.0.addresses');
    }

    #[Test]
    public function customers_need_sign_in(): void
    {
        $this->getJson('/api/v1/customers')->assertUnauthorized();
        $this->postJson('/api/v1/customers', ['name' => 'x', 'mobile' => '0944123456'])->assertUnauthorized();
    }
}
