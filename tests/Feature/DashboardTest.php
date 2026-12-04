<?php

namespace Tests\Feature;

use App\Models\Captain;
use App\Models\CaptainAbsence;
use App\Models\Order;
use App\Models\User;
use App\Services\SettingsService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * The operations board (SRS §5.1 screen 02, §3.3, §3.5).
 */
class DashboardTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class);
        $this->staff = User::factory()->linked()->create();
        Carbon::setTestNow(Carbon::parse('2026-12-03 15:00', 'Asia/Damascus'));
    }

    #[Test]
    public function the_queue_is_the_waiting_orders_oldest_first(): void
    {
        $newer = Order::factory()->create(['created_at' => now()->subMinutes(5)]);
        $older = Order::factory()->create(['created_at' => now()->subMinutes(20)]);
        Order::factory()->withCaptain()->create();
        Order::factory()->delivered()->create();

        $this->dashboard()
            ->assertOk()
            ->assertJsonPath('data.server_time', '2026-12-03T15:00:00+03:00')
            ->assertJsonPath('data.work_day', '2026-12-03')
            ->assertJsonPath('data.queue.*.id', [$older->id, $newer->id])
            ->assertJsonPath('data.queue.0.captain', null)
            ->assertJsonPath('data.queue.0.alerts.waiting_minutes', 20)
            ->assertJsonPath('data.queue.0.alerts.is_waiting_alert', true)
            ->assertJsonPath('data.queue.1.alerts.is_waiting_alert', false);
    }

    #[Test]
    public function the_captains_are_split_into_available_busy_and_absent(): void
    {
        $second = Captain::factory()->create(['name' => 'سامر', 'last_freed_at' => now()->subMinutes(10)]);
        $first = Captain::factory()->create(['name' => 'أحمد', 'last_freed_at' => now()->subMinutes(40)]);
        $busy = Captain::factory()->create(['name' => 'خالد']);
        $absent = Captain::factory()->create(['name' => 'غائب']);
        Captain::factory()->inactive()->create(['name' => 'موقوف']);

        $late = Order::factory()->withCaptain($busy)->create(['assigned_at' => now()->subMinutes(70)]);
        CaptainAbsence::factory()->for($absent)->create(['recorded_by' => $this->staff->id]);

        $this->dashboard()
            ->assertOk()
            ->assertJsonPath('data.captains.available.*.id', [$first->id, $second->id])
            ->assertJsonPath('data.captains.available.*.queue_position', [1, 2])
            ->assertJsonPath('data.captains.busy.*.id', [$busy->id])
            ->assertJsonPath('data.captains.busy.0.open_orders_count', 1)
            ->assertJsonPath('data.captains.busy.0.current_orders.0.id', $late->id)
            ->assertJsonPath('data.captains.busy.0.current_orders.0.late_minutes', 70)
            ->assertJsonPath('data.captains.busy.0.current_orders.0.is_late', true)
            ->assertJsonPath('data.captains.absent.*.id', [$absent->id])
            ->assertJsonPath('data.captains.absent.0.status', 'absent');
    }

    #[Test]
    public function a_full_captain_is_with_the_busy_ones(): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'max_open_orders_per_captain'], ['value' => json_encode(1)]);
        app(SettingsService::class)->flush();
        $full = Captain::factory()->create();
        Order::factory()->withCaptain($full)->create();

        $this->dashboard()
            ->assertJsonPath('data.captains.busy.0.id', $full->id)
            ->assertJsonPath('data.captains.busy.0.status', 'full')
            ->assertJsonPath('data.captains.busy.0.selectable', false);
    }

    #[Test]
    public function the_counts_start_at_six_in_the_morning_not_at_midnight(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-04 02:00', 'Asia/Damascus'));

        // Work day 2026-12-03: from 06:00 on the 3rd to 06:00 on the 4th.
        Order::factory()->create(['created_at' => Carbon::parse('2026-12-03 05:59', 'Asia/Damascus')]);
        Order::factory()->create(['created_at' => Carbon::parse('2026-12-03 06:00', 'Asia/Damascus')]);
        Order::factory()->delivered()->create(['created_at' => Carbon::parse('2026-12-03 23:30', 'Asia/Damascus')]);
        Order::factory()->cancelled()->create(['created_at' => Carbon::parse('2026-12-04 01:00', 'Asia/Damascus')]);
        Order::factory()->withCaptain()->create(['created_at' => Carbon::parse('2026-12-04 01:59', 'Asia/Damascus')]);

        $this->dashboard()
            ->assertJsonPath('data.work_day', '2026-12-03')
            ->assertJsonPath('data.today_counts', ['NEW' => 1, 'CAPTAIN_WITH' => 1, 'DELIVERED' => 1, 'CANCELLED' => 1]);

        // At 06:00 a new work day starts with zero orders.
        Carbon::setTestNow(Carbon::parse('2026-12-04 06:00', 'Asia/Damascus'));

        $this->dashboard()
            ->assertJsonPath('data.work_day', '2026-12-04')
            ->assertJsonPath('data.today_counts', ['NEW' => 0, 'CAPTAIN_WITH' => 0, 'DELIVERED' => 0, 'CANCELLED' => 0]);
    }

    #[Test]
    public function staff_see_no_balance_and_the_admin_neither(): void
    {
        $captain = Captain::factory()->create();
        Order::factory()->delivered($captain)->create(['office_share' => 50]);
        $admin = User::factory()->admin()->linked()->create();

        $this->dashboard()->assertJsonMissingPath('data.captains.available.0.balance');
        $this->actingAsClerkUser($admin)->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonMissingPath('data.captains.available.0.balance');
    }

    #[Test]
    public function the_number_of_queries_does_not_grow_with_the_data(): void
    {
        // One of each first: an eager load with no parent runs no query.
        $this->addBoardData();
        $one = $this->queries();

        foreach (range(1, 5) as $i) {
            $this->addBoardData();
        }

        $this->assertSame($one, $this->queries());
    }

    #[Test]
    public function a_guest_is_refused(): void
    {
        $this->getJson('/api/v1/dashboard')->assertUnauthorized();
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    private function dashboard(): TestResponse
    {
        return $this->actingAsClerkUser($this->staff)->getJson('/api/v1/dashboard');
    }

    private function addBoardData(): void
    {
        Order::factory()->count(2)->withCaptain(Captain::factory()->create())->create();
        Order::factory()->create();
        Captain::factory()->create();
        CaptainAbsence::factory()->for(Captain::factory())->create(['recorded_by' => $this->staff->id]);
    }

    private function queries(): int
    {
        $this->actingAsClerkUser($this->staff);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->dashboard()->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
