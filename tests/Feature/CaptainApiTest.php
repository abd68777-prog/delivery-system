<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Models\ActivityLog;
use App\Models\Captain;
use App\Models\CaptainAbsence;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * Captains (SRS §3.1, screens 08 and 09).
 */
class CaptainApiTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $admin;

    private User $staff;

    private int $orderNumber = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->admin = User::factory()->admin()->linked()->create();
        $this->staff = User::factory()->linked()->create(['name' => 'الموظف']);
    }

    #[Test]
    public function an_admin_adds_a_captain_who_is_available_at_once(): void
    {
        $this->actingAsClerkUser($this->admin)
            ->postJson('/api/v1/captains', ['name' => ' أحمد ', 'mobile' => '+963 944 123 456', 'notes' => 'دراجة نارية'])
            ->assertCreated()
            ->assertJson(['data' => [
                'name' => 'أحمد',
                'mobile' => '0944123456',
                'notes' => 'دراجة نارية',
                'is_active' => true,
                'whatsapp_url' => 'https://wa.me/963944123456',
                'status' => 'available',
                'open_orders_count' => 0,
                'selectable' => true,
                'current_orders' => [],
                'absence' => null,
            ]]);

        $log = ActivityLog::query()->sole();
        $this->assertSame(EntityType::Captain, $log->entity_type);
        $this->assertSame(ActivityEvent::Created, $log->event);
    }

    #[Test]
    public function the_mobile_is_required_normalized_and_unique(): void
    {
        $owner = Captain::factory()->create(['name' => 'سامر', 'mobile' => '0944123456']);

        $this->actingAsClerkUser($this->admin)
            ->postJson('/api/v1/captains', ['name' => 'أحمد'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.mobile.0', 'حقل رقم الموبايل مطلوب.');

        $this->actingAsClerkUser($this->admin)
            ->postJson('/api/v1/captains', ['name' => 'أحمد', 'mobile' => '00963944123456'])
            ->assertConflict()
            ->assertExactJson([
                'message' => 'هذا الرقم مسجّل للكابتن «سامر».',
                'code' => 'CAPTAIN_MOBILE_TAKEN',
                'context' => ['captain_id' => $owner->id],
            ]);
    }

    #[Test]
    public function an_admin_edits_a_captain_and_only_the_changes_are_logged(): void
    {
        $captain = Captain::factory()->create(['name' => 'أحمد', 'mobile' => '0944123456']);

        $this->actingAsClerkUser($this->admin)
            ->putJson("/api/v1/captains/{$captain->id}", ['name' => 'أحمد', 'mobile' => '0955111222', 'notes' => 'سيارة'])
            ->assertOk()
            ->assertJsonPath('data.mobile', '0955111222')
            ->assertJsonPath('data.whatsapp_url', 'https://wa.me/963955111222');

        $log = ActivityLog::query()->sole();
        $this->assertEquals(['mobile' => '0944123456', 'notes' => null], $log->before);
        $this->assertEquals(['mobile' => '0955111222', 'notes' => 'سيارة'], $log->after);
    }

    #[Test]
    public function a_captain_with_an_open_order_cannot_be_deactivated(): void
    {
        $captain = Captain::factory()->create();
        $this->giveOrder($captain);

        $this->actingAsClerkUser($this->admin)
            ->postJson("/api/v1/captains/{$captain->id}/deactivate")
            ->assertConflict()
            ->assertExactJson([
                'message' => 'معه طلب مفتوح، أغلقه أو انقله أولًا.',
                'code' => 'CAPTAIN_HAS_OPEN_ORDER',
                'context' => ['captain_id' => $captain->id],
            ]);

        $this->assertTrue($captain->fresh()?->is_active);
        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function a_captain_without_open_orders_is_deactivated_and_reactivated(): void
    {
        $captain = Captain::factory()->create();
        $this->giveOrder($captain, 'DELIVERED'); // closed orders do not block

        $this->actingAsClerkUser($this->admin)
            ->postJson("/api/v1/captains/{$captain->id}/deactivate")
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.selectable', false);

        $this->actingAsClerkUser($this->admin)
            ->postJson("/api/v1/captains/{$captain->id}/activate")
            ->assertOk()
            ->assertJsonPath('data.status', 'available');

        $events = ActivityLog::query()->orderBy('id')->pluck('event')->all();
        $this->assertSame([ActivityEvent::Deactivated, ActivityEvent::Activated], $events);
    }

    #[Test]
    public function a_deactivated_captain_leaves_the_list_but_the_admin_can_see_him(): void
    {
        $active = Captain::factory()->create(['name' => 'أحمد']);
        $inactive = Captain::factory()->inactive()->create(['name' => 'باسل']);

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/captains?include_inactive=1')
            ->assertOk()
            ->assertJsonPath('data.*.id', [$active->id]);

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/captains')
            ->assertJsonPath('data.*.id', [$active->id]);

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/captains?include_inactive=1')
            ->assertJsonPath('data.*.id', [$active->id, $inactive->id]);

        // Still there for reports and accounting.
        $this->actingAsClerkUser($this->admin)
            ->getJson("/api/v1/captains/{$inactive->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');
    }

    #[Test]
    public function the_status_is_computed_from_orders_absences_and_the_limit(): void
    {
        $available = Captain::factory()->create(['name' => 'أ']);
        $busy = Captain::factory()->create(['name' => 'ب']);
        $full = Captain::factory()->create(['name' => 'ت']);
        $absent = Captain::factory()->create(['name' => 'ث']);
        $returned = Captain::factory()->create(['name' => 'ج']);

        $this->giveOrder($busy);
        $this->giveOrder($full);
        $this->giveOrder($full); // the default limit is 2
        CaptainAbsence::factory()->for($absent)->create(['recorded_by' => $this->staff->id, 'note' => 'مريض']);
        CaptainAbsence::factory()->for($returned)->returned()->create(['recorded_by' => $this->staff->id]);
        CaptainAbsence::factory()->for($available)->on('2020-01-01')->create(['recorded_by' => $this->staff->id]); // an old day

        $response = $this->actingAsClerkUser($this->staff)->getJson('/api/v1/captains')->assertOk();

        /** @var list<array{name: string, status: string, selectable: bool}> $captains */
        $captains = $response->json('data');

        $this->assertSame(
            ['أ' => 'available', 'ب' => 'busy', 'ت' => 'full', 'ث' => 'absent', 'ج' => 'available'],
            array_column($captains, 'status', 'name'),
        );
        $this->assertSame(
            ['أ' => true, 'ب' => true, 'ت' => false, 'ث' => false, 'ج' => true],
            array_column($captains, 'selectable', 'name'),
        );
        $response->assertJsonPath('data.3.absence.note', 'مريض')
            ->assertJsonPath('data.3.absence.recorded_by.name', 'الموظف')
            ->assertJsonPath('data.1.current_orders.0.address_text', 'المزة')
            ->assertJsonPath('data.2.open_orders_count', 2);
    }

    #[Test]
    public function the_file_shows_open_orders_and_absences(): void
    {
        $captain = Captain::factory()->create();
        $this->giveOrder($captain);
        $this->giveOrder($captain, 'DELIVERED');
        CaptainAbsence::factory()->for($captain)->on('2026-11-01')->returned()->create(['recorded_by' => $this->staff->id]);
        CaptainAbsence::factory()->for($captain)->on('2026-11-15')->create(['recorded_by' => $this->staff->id]);

        $this->actingAsClerkUser($this->staff)
            ->getJson("/api/v1/captains/{$captain->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.open_orders')
            ->assertJsonPath('data.open_orders.0.status', 'CAPTAIN_WITH')
            ->assertJsonPath('data.open_orders.0.captain.id', $captain->id)
            ->assertJsonPath('data.absences.*.work_day', ['2026-11-15', '2026-11-01'])
            ->assertJsonMissingPath('data.balance');
    }

    #[Test]
    public function the_list_searches_by_name_or_mobile(): void
    {
        $ahmad = Captain::factory()->create(['name' => 'أحمد', 'mobile' => '0944123456']);
        Captain::factory()->create(['name' => 'سامر', 'mobile' => '0955111222']);

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/captains?q=أحم')
            ->assertJsonPath('data.*.id', [$ahmad->id]);

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/captains?q=0944')
            ->assertJsonPath('data.*.id', [$ahmad->id]);
    }

    #[Test]
    public function staff_cannot_add_edit_or_deactivate_captains(): void
    {
        $captain = Captain::factory()->create();

        $requests = [
            ['postJson', '/api/v1/captains', ['name' => 'أحمد', 'mobile' => '0944000000']],
            ['putJson', "/api/v1/captains/{$captain->id}", ['name' => 'أحمد', 'mobile' => '0944000000']],
            ['postJson', "/api/v1/captains/{$captain->id}/deactivate", []],
            ['postJson', "/api/v1/captains/{$captain->id}/activate", []],
        ];

        foreach ($requests as [$method, $uri, $data]) {
            $this->actingAsClerkUser($this->staff)->{$method}($uri, $data)
                ->assertForbidden()
                ->assertJsonPath('code', 'FORBIDDEN');
        }

        $this->assertSame(1, Captain::query()->count());
        $this->assertTrue($captain->fresh()?->is_active);
        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function captains_cannot_be_deleted(): void
    {
        $captain = Captain::factory()->create();

        $this->actingAsClerkUser($this->admin)
            ->deleteJson("/api/v1/captains/{$captain->id}")
            ->assertStatus(405);

        $this->assertNotNull($captain->fresh());
    }

    #[Test]
    public function an_unknown_captain_is_not_found(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/captains/999999')
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    }

    private function giveOrder(Captain $captain, string $status = 'CAPTAIN_WITH'): void
    {
        $customer = Customer::factory()->create();
        $address = CustomerAddress::factory()->for($customer)->create(['text' => 'المزة']);

        DB::table('orders')->insert([
            'number' => ++$this->orderNumber,
            'customer_id' => $customer->id,
            'address_id' => $address->id,
            'customer_name' => $customer->name,
            'customer_mobile' => $customer->mobile,
            'address_text' => 'المزة',
            'body' => "طلب\nسطر ثان",
            'fee' => 150,
            'captain_id' => $captain->id,
            'status' => $status,
            'assigned_at' => now()->subMinutes(5),
            'closed_at' => $status === 'CAPTAIN_WITH' ? null : now(),
            'created_by' => $this->staff->id,
            'created_at' => now()->subMinutes(10),
            'updated_at' => now(),
        ]);
    }
}
