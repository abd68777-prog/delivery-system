<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\User;
use App\Services\AddressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * A customer's addresses (SRS §2.1, screen 07).
 */
class AddressApiTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $staff;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->staff = User::factory()->linked()->create();
        $this->customer = Customer::factory()->create(['mobile' => '0944123456']);
    }

    #[Test]
    public function an_address_is_added_with_an_optional_label_and_logged(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/customers/{$this->customer->id}/addresses", ['text' => ' المزة، جانب الجامع، طابق 3 ', 'label' => ' بيت '])
            ->assertCreated()
            ->assertExactJson(['data' => [
                'id' => CustomerAddress::query()->sole()->id,
                'customer_id' => $this->customer->id,
                'label' => 'بيت',
                'text' => 'المزة، جانب الجامع، طابق 3',
                'area' => null,
                'is_hidden' => false,
                'last_used_at' => null,
            ]]);

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/customers/{$this->customer->id}/addresses", ['text' => 'الشعلان'])
            ->assertCreated()
            ->assertJsonPath('data.label', null);

        $logs = ActivityLog::query()->get();
        $this->assertCount(2, $logs);
        $this->assertSame(EntityType::Address, $logs[0]->entity_type);
        $this->assertSame(ActivityEvent::Created, $logs[0]->event);
        $this->assertSame(false, $logs[0]->after['is_hidden'] ?? null);
    }

    #[Test]
    public function the_text_is_required(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/customers/{$this->customer->id}/addresses", ['text' => '  ', 'label' => str_repeat('x', 51)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.text.0', 'حقل العنوان مطلوب.')
            ->assertJsonPath('errors.label.0', 'يجب ألا يتجاوز طول التسمية 50 حرفاً.');
    }

    #[Test]
    public function a_customer_can_have_many_addresses(): void
    {
        CustomerAddress::factory()->for($this->customer)->count(12)->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/customers/{$this->customer->id}/addresses", ['text' => 'العنوان 13'])
            ->assertCreated();

        $this->assertSame(13, $this->customer->addresses()->count());
    }

    #[Test]
    public function an_address_is_edited_and_only_the_changes_are_logged(): void
    {
        $address = CustomerAddress::factory()->for($this->customer)->create(['label' => 'بيت', 'text' => 'المزة']);

        $this->actingAsClerkUser($this->staff)
            ->putJson("/api/v1/addresses/{$address->id}", ['text' => 'المزة فيلات', 'label' => 'بيت'])
            ->assertOk()
            ->assertJsonPath('data.text', 'المزة فيلات');

        $log = ActivityLog::query()->sole();
        $this->assertSame(['text' => 'المزة'], $log->before);
        $this->assertSame(['text' => 'المزة فيلات'], $log->after);
    }

    #[Test]
    public function the_last_used_address_comes_first_after_an_old_one_is_used(): void
    {
        $home = CustomerAddress::factory()->for($this->customer)->usedAt('2026-12-01 10:00:00')->create(['label' => 'بيت']);
        $work = CustomerAddress::factory()->for($this->customer)->usedAt('2026-11-01 10:00:00')->create(['label' => 'شغل']);

        $this->assertLookupOrder([$home->id, $work->id]);

        // An order is saved on the old address.
        app(AddressService::class)->markUsed($work, Carbon::parse('2026-12-02 09:00:00'));

        $this->assertLookupOrder([$work->id, $home->id]);
    }

    #[Test]
    public function a_hidden_address_leaves_the_lookup_but_stays_on_its_old_order(): void
    {
        $address = CustomerAddress::factory()->for($this->customer)->create(['text' => 'المزة']);
        $other = CustomerAddress::factory()->for($this->customer)->create();
        DB::table('orders')->insert([
            'number' => 1, 'customer_id' => $this->customer->id, 'address_id' => $address->id,
            'customer_name' => $this->customer->name, 'customer_mobile' => '0944123456', 'address_text' => 'المزة',
            'body' => 'طلب', 'fee' => 150, 'status' => 'DELIVERED', 'created_by' => $this->staff->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/addresses/{$address->id}/hide")
            ->assertOk()
            ->assertJsonPath('data.is_hidden', true);

        $this->assertLookupOrder([$other->id]);

        // Still in the database and on the order.
        $this->assertTrue($address->fresh()?->is_hidden);
        $order = DB::table('orders')->sole();
        $this->assertSame($address->id, $order->address_id);
        $this->assertSame('المزة', $order->address_text);

        // Still in the customer's file when asked for.
        $this->actingAsClerkUser($this->staff)
            ->getJson("/api/v1/customers/{$this->customer->id}?include_hidden_addresses=true")
            ->assertJsonCount(2, 'data.addresses');

        $log = ActivityLog::query()->sole();
        $this->assertSame(['is_hidden' => false], $log->before);
        $this->assertSame(['is_hidden' => true], $log->after);
    }

    #[Test]
    public function hiding_twice_changes_nothing(): void
    {
        $address = CustomerAddress::factory()->for($this->customer)->hidden()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/addresses/{$address->id}/hide")
            ->assertOk();

        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function editing_an_address_does_not_change_old_orders(): void
    {
        $address = CustomerAddress::factory()->for($this->customer)->create(['text' => 'المزة']);
        DB::table('orders')->insert([
            'number' => 1, 'customer_id' => $this->customer->id, 'address_id' => $address->id,
            'customer_name' => $this->customer->name, 'customer_mobile' => '0944123456', 'address_text' => 'المزة',
            'body' => 'طلب', 'fee' => 150, 'status' => 'DELIVERED', 'created_by' => $this->staff->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAsClerkUser($this->staff)
            ->putJson("/api/v1/addresses/{$address->id}", ['text' => 'كفرسوسة'])
            ->assertOk();

        $this->assertSame('المزة', DB::table('orders')->sole()->address_text);
    }

    #[Test]
    public function addresses_cannot_be_deleted(): void
    {
        $address = CustomerAddress::factory()->for($this->customer)->create();

        $this->actingAsClerkUser($this->staff)
            ->deleteJson("/api/v1/addresses/{$address->id}")
            ->assertStatus(405);

        $this->assertNotNull($address->fresh());
    }

    #[Test]
    public function unknown_customers_and_addresses_are_not_found(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->postJson('/api/v1/customers/999999/addresses', ['text' => 'x'])
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        $this->actingAsClerkUser($this->staff)
            ->postJson('/api/v1/addresses/999999/hide')
            ->assertNotFound();
    }

    #[Test]
    public function addresses_need_sign_in(): void
    {
        $address = CustomerAddress::factory()->for($this->customer)->create();

        $this->postJson("/api/v1/addresses/{$address->id}/hide")->assertUnauthorized();
        $this->assertFalse($address->fresh()?->is_hidden);
    }

    /**
     * @param  list<int>  $ids
     */
    private function assertLookupOrder(array $ids): void
    {
        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/customers/lookup?mobile=0944123456')
            ->assertOk()
            ->assertJsonPath('data.addresses.*.id', $ids);
    }
}
