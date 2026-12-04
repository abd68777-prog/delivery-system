<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Models\ActivityLog;
use App\Models\Area;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * Delivery areas: the address picker for everyone, managed by the admin, and
 * copied on the order so the statistics count each order where it went.
 */
class AreaApiTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $admin;

    private User $staff;

    private Area $mazzeh;

    private Area $closed;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->admin = User::factory()->admin()->linked()->create();
        $this->staff = User::factory()->linked()->create();
        $this->mazzeh = Area::create(['name' => 'المزة']);
        $this->closed = Area::create(['name' => 'الشعلان', 'is_active' => false]);
        $this->customer = Customer::factory()->create();
    }

    #[Test]
    public function the_picker_lists_active_areas_by_name(): void
    {
        $baramkeh = Area::create(['name' => 'البرامكة']);

        foreach ([$this->admin, $this->staff] as $user) {
            $this->actingAsClerkUser($user)
                ->getJson('/api/v1/areas')
                ->assertOk()
                ->assertExactJson(['data' => [
                    ['id' => $baramkeh->id, 'name' => 'البرامكة', 'is_active' => true],
                    ['id' => $this->mazzeh->id, 'name' => 'المزة', 'is_active' => true],
                ]]);
        }
    }

    #[Test]
    public function the_admin_sees_inactive_areas_too_but_staff_does_not(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/areas?active_only=false')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/areas?active_only=false')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    #[Test]
    public function an_admin_adds_renames_and_deactivates_an_area_and_it_is_logged(): void
    {
        $id = $this->actingAsClerkUser($this->admin)
            ->postJson('/api/v1/areas', ['name' => '  مشروع   دمر '])
            ->assertCreated()
            ->assertJsonPath('data.name', 'مشروع دمر')
            ->assertJsonPath('data.is_active', true)
            ->json('data.id');

        $this->actingAsClerkUser($this->admin)
            ->putJson("/api/v1/areas/{$id}", ['name' => 'دمر', 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.name', 'دمر')
            ->assertJsonPath('data.is_active', false);

        $logs = ActivityLog::query()->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame(EntityType::Area, $logs[0]->entity_type);
        $this->assertSame(ActivityEvent::Created, $logs[0]->event);
        $this->assertSame(['name' => 'مشروع دمر', 'is_active' => true], $logs[1]->before);
        $this->assertSame(['name' => 'دمر', 'is_active' => false], $logs[1]->after);
    }

    #[Test]
    public function the_same_name_cannot_be_used_twice(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->postJson('/api/v1/areas', ['name' => 'الشعلان'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'اسم المنطقة مستخدم من قبل.');

        $this->actingAsClerkUser($this->admin)
            ->putJson("/api/v1/areas/{$this->mazzeh->id}", ['name' => 'المزة'])
            ->assertOk();
    }

    #[Test]
    public function only_the_admin_manages_areas(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->postJson('/api/v1/areas', ['name' => 'دمر'])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->actingAsClerkUser($this->staff)
            ->putJson("/api/v1/areas/{$this->mazzeh->id}", ['name' => 'دمر'])
            ->assertForbidden();

        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function areas_need_sign_in(): void
    {
        $this->getJson('/api/v1/areas')->assertUnauthorized();
    }

    #[Test]
    public function an_address_takes_an_active_area_only(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/customers/{$this->customer->id}/addresses", ['text' => 'الشعلان، بناية 2', 'area_id' => $this->closed->id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.area_id.0', 'اختر منطقة من المناطق الفعّالة.');

        $id = $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/customers/{$this->customer->id}/addresses", ['text' => 'المزة، بناية 4', 'area_id' => $this->mazzeh->id])
            ->assertCreated()
            ->assertJsonPath('data.area', ['id' => $this->mazzeh->id, 'name' => 'المزة'])
            ->json('data.id');

        $this->assertSame($this->mazzeh->id, ActivityLog::query()->sole()->after['area_id'] ?? null);

        // Not sent: the area stays. null: removed.
        $this->actingAsClerkUser($this->staff)
            ->putJson("/api/v1/addresses/{$id}", ['text' => 'المزة، بناية 5'])
            ->assertOk()
            ->assertJsonPath('data.area.id', $this->mazzeh->id);

        $this->actingAsClerkUser($this->staff)
            ->putJson("/api/v1/addresses/{$id}", ['text' => 'المزة، بناية 5', 'area_id' => null])
            ->assertOk()
            ->assertJsonPath('data.area', null);
    }

    #[Test]
    public function the_customer_file_shows_each_address_area(): void
    {
        CustomerAddress::factory()->for($this->customer)->create(['area_id' => $this->closed->id, 'last_used_at' => now()]);
        CustomerAddress::factory()->for($this->customer)->create(['area_id' => null]);

        $this->actingAsClerkUser($this->staff)
            ->getJson("/api/v1/customers/{$this->customer->id}")
            ->assertOk()
            ->assertJsonPath('data.addresses.0.area', ['id' => $this->closed->id, 'name' => 'الشعلان'])
            ->assertJsonPath('data.addresses.1.area', null);
    }

    #[Test]
    public function the_order_keeps_the_area_it_was_saved_with(): void
    {
        $this->seed(SettingsSeeder::class);
        Carbon::setTestNow('2026-12-04 12:00');
        $address = CustomerAddress::factory()->for($this->customer)->create(['area_id' => $this->mazzeh->id]);

        $orderId = $this->actingAsClerkUser($this->staff)
            ->postJson('/api/v1/orders', [
                'client_uuid' => (string) Str::uuid(),
                'customer_id' => $this->customer->id,
                'address_id' => $address->id,
                'body' => 'ربطة خبز',
            ])
            ->assertCreated()
            ->assertJsonPath('data.area', ['id' => $this->mazzeh->id, 'name' => 'المزة'])
            ->json('data.id');

        // Editing the address later does not move the old order.
        $baramkeh = Area::create(['name' => 'البرامكة']);
        $this->actingAsClerkUser($this->staff)
            ->putJson("/api/v1/addresses/{$address->id}", ['text' => 'البرامكة', 'area_id' => $baramkeh->id])
            ->assertOk();

        $this->assertSame($this->mazzeh->id, Order::query()->findOrFail($orderId)->area_id);

        // Choosing the address again on the order copies its new area.
        $other = CustomerAddress::factory()->for($this->customer)->create(['area_id' => null]);
        $updatedAt = Order::query()->findOrFail($orderId)->updated_at?->toIso8601String();

        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$orderId}", ['updated_at' => $updatedAt, 'address_id' => $other->id])
            ->assertOk()
            ->assertJsonPath('data.area', null);

        $updatedAt = Order::query()->findOrFail($orderId)->updated_at?->toIso8601String();

        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$orderId}", ['updated_at' => $updatedAt, 'address_id' => $address->id])
            ->assertOk()
            ->assertJsonPath('data.area', ['id' => $baramkeh->id, 'name' => 'البرامكة']);

        $this->assertSame(['area_id' => $baramkeh->id], array_intersect_key(
            ActivityLog::query()->where('entity_type', EntityType::Order)->latest('id')->firstOrFail()->after ?? [],
            ['area_id' => true],
        ));
    }
}
