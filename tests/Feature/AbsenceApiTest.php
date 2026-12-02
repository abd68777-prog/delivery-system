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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * Absent and present (SRS §3.2, §3.6).
 */
class AbsenceApiTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $staff;

    private Captain $captain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->staff = User::factory()->linked()->create(['name' => 'الموظف']);
        $this->captain = Captain::factory()->create();
    }

    #[Test]
    public function staff_marks_a_captain_absent_for_the_current_work_day(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 10:00', 'Asia/Damascus'));

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/captains/{$this->captain->id}/absent", ['note' => ' مريض '])
            ->assertOk()
            ->assertJsonPath('data.status', 'absent')
            ->assertJsonPath('data.selectable', false)
            ->assertJsonPath('data.absence.work_day', '2026-12-02')
            ->assertJsonPath('data.absence.note', 'مريض')
            ->assertJsonPath('data.absence.recorded_by', ['id' => $this->staff->id, 'name' => 'الموظف'])
            ->assertJsonPath('data.absence.recorded_at', '2026-12-02T10:00:00+03:00')
            ->assertJsonPath('data.absence.returned_at', null);

        $log = ActivityLog::query()->sole();
        $this->assertSame(EntityType::Absence, $log->entity_type);
        $this->assertSame(ActivityEvent::Absent, $log->event);
        $this->assertSame($this->staff->id, $log->user_id);
    }

    #[Test]
    public function an_absence_at_23_still_counts_at_3_and_ends_at_6(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 23:00', 'Asia/Damascus'));
        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/captains/{$this->captain->id}/absent")
            ->assertOk()
            ->assertJsonPath('data.absence.work_day', '2026-12-02');

        $this->travelTo(Carbon::parse('2026-12-03 03:00', 'Asia/Damascus'));
        $this->assertCaptainStatus('absent');

        $this->travelTo(Carbon::parse('2026-12-03 05:59', 'Asia/Damascus'));
        $this->assertCaptainStatus('absent');

        // The next work day starts: present again, without any job.
        $this->travelTo(Carbon::parse('2026-12-03 06:00', 'Asia/Damascus'));
        $this->assertCaptainStatus('available');

        // The absence stays on record.
        $this->assertSame(1, CaptainAbsence::query()->count());
    }

    #[Test]
    public function an_absence_at_2_belongs_to_the_previous_work_day(): void
    {
        $this->travelTo(Carbon::parse('2026-12-03 02:00', 'Asia/Damascus'));

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/captains/{$this->captain->id}/absent")
            ->assertJsonPath('data.absence.work_day', '2026-12-02');

        $this->travelTo(Carbon::parse('2026-12-03 06:00', 'Asia/Damascus'));
        $this->assertCaptainStatus('available');
    }

    #[Test]
    public function a_captain_with_an_open_order_cannot_be_marked_absent(): void
    {
        $this->giveOrder($this->captain);

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/captains/{$this->captain->id}/absent")
            ->assertConflict()
            ->assertExactJson([
                'message' => 'معه طلب مفتوح، أغلقه أو انقله أولًا.',
                'code' => 'CAPTAIN_HAS_OPEN_ORDER',
                'context' => ['captain_id' => $this->captain->id],
            ]);

        $this->assertSame(0, CaptainAbsence::query()->count());
        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function a_captain_already_absent_today_is_refused(): void
    {
        CaptainAbsence::factory()->for($this->captain)->create(['recorded_by' => $this->staff->id]);

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/captains/{$this->captain->id}/absent")
            ->assertConflict()
            ->assertJsonPath('code', 'CAPTAIN_ALREADY_ABSENT')
            ->assertJsonPath('message', 'الكابتن مسجّل غائبًا اليوم.');
    }

    #[Test]
    public function a_deactivated_captain_cannot_be_marked_absent(): void
    {
        $inactive = Captain::factory()->inactive()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/captains/{$inactive->id}/absent")
            ->assertConflict()
            ->assertJsonPath('code', 'CAPTAIN_INACTIVE');
    }

    #[Test]
    public function present_makes_the_captain_available_and_keeps_the_absence(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 09:00', 'Asia/Damascus'));
        CaptainAbsence::factory()->for($this->captain)->create(['recorded_by' => $this->staff->id, 'note' => 'مريض']);

        $this->travelTo(Carbon::parse('2026-12-02 13:30', 'Asia/Damascus'));
        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/captains/{$this->captain->id}/present")
            ->assertOk()
            ->assertJsonPath('data.status', 'available')
            ->assertJsonPath('data.absence.note', 'مريض')
            ->assertJsonPath('data.absence.returned_at', '2026-12-02T13:30:00+03:00');

        $this->assertNotNull(CaptainAbsence::query()->sole()->returned_at);

        $log = ActivityLog::query()->sole();
        $this->assertSame(ActivityEvent::Present, $log->event);
        $this->assertSame(['returned_at' => null], $log->before);
    }

    #[Test]
    public function present_is_refused_for_a_captain_who_is_not_absent(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/captains/{$this->captain->id}/present")
            ->assertConflict()
            ->assertExactJson([
                'message' => 'الكابتن غير مسجّل غائبًا اليوم.',
                'code' => 'CAPTAIN_NOT_ABSENT',
                'context' => ['captain_id' => $this->captain->id],
            ]);

        // Yesterday's absence does not count either.
        CaptainAbsence::factory()->for($this->captain)->on('2020-01-01')->create(['recorded_by' => $this->staff->id]);

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/captains/{$this->captain->id}/present")
            ->assertJsonPath('code', 'CAPTAIN_NOT_ABSENT');
    }

    #[Test]
    public function absent_again_after_present_on_the_same_day_reopens_the_absence(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 09:00', 'Asia/Damascus'));
        CaptainAbsence::factory()->for($this->captain)->returned()->create(['recorded_by' => $this->staff->id]);

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/captains/{$this->captain->id}/absent", ['note' => 'رجع مريض'])
            ->assertOk()
            ->assertJsonPath('data.status', 'absent')
            ->assertJsonPath('data.absence.note', 'رجع مريض')
            ->assertJsonPath('data.absence.returned_at', null);

        $this->assertSame(1, CaptainAbsence::query()->count());
    }

    #[Test]
    public function the_note_is_limited(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/captains/{$this->captain->id}/absent", ['note' => str_repeat('x', 256)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.note.0', 'يجب ألا يتجاوز طول الملاحظة 255 حرفاً.');
    }

    #[Test]
    public function absences_need_sign_in_and_an_existing_captain(): void
    {
        $this->postJson("/api/v1/captains/{$this->captain->id}/absent")->assertUnauthorized();

        $this->actingAsClerkUser($this->staff)
            ->postJson('/api/v1/captains/999999/absent')
            ->assertNotFound();
    }

    private function assertCaptainStatus(string $status): void
    {
        $this->actingAsClerkUser($this->staff)
            ->getJson("/api/v1/captains/{$this->captain->id}")
            ->assertOk()
            ->assertJsonPath('data.status', $status);
    }

    private function giveOrder(Captain $captain): void
    {
        $customer = Customer::factory()->create();
        $address = CustomerAddress::factory()->for($customer)->create();

        DB::table('orders')->insert([
            'number' => 1, 'customer_id' => $customer->id, 'address_id' => $address->id,
            'customer_name' => $customer->name, 'customer_mobile' => $customer->mobile, 'address_text' => $address->text,
            'body' => 'طلب', 'fee' => 150, 'captain_id' => $captain->id, 'status' => 'CAPTAIN_WITH',
            'assigned_at' => now(), 'created_by' => $this->staff->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
