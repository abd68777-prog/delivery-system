<?php

namespace Tests\Feature;

use App\Models\Captain;
use App\Models\CaptainAbsence;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\User;
use App\Services\CaptainStatusService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * The computed status and the queue (SRS §3.3, §3.4, §3.6).
 */
class CaptainQueueTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $staff;

    private int $orderNumber = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->staff = User::factory()->linked()->create();
    }

    #[Test]
    public function the_srs_example_the_longest_waiting_comes_first(): void
    {
        // Freed at 2:20, 2:40 and 2:00: the picker shows Ahmad, Samer, Khaled.
        $samer = $this->captainFreedAt('سامر', '2026-12-02 14:20');
        $khaled = $this->captainFreedAt('خالد', '2026-12-02 14:40');
        $ahmad = $this->captainFreedAt('أحمد', '2026-12-02 14:00');

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/captains/selectable')
            ->assertOk()
            ->assertJsonPath('data.*.name', ['أحمد', 'سامر', 'خالد'])
            ->assertJsonPath('data.*.queue_position', [1, 2, 3])
            ->assertJsonPath('data.0.waiting_since', '2026-12-02T14:00:00+03:00')
            ->assertJsonPath('data.*.id', [$ahmad->id, $samer->id, $khaled->id]);
    }

    #[Test]
    public function the_picker_lists_available_then_busy_then_full_without_absent_or_inactive(): void
    {
        $available = $this->captainFreedAt('متاح', '2026-12-02 14:00');
        $busyWithTwo = Captain::factory()->create(['name' => 'مشغول باثنين']);
        $busyWithOne = Captain::factory()->create(['name' => 'مشغول بواحد']);
        $full = Captain::factory()->create(['name' => 'ممتلئ']);
        $absent = Captain::factory()->create(['name' => 'غائب']);
        Captain::factory()->inactive()->create(['name' => 'موقوف']);

        $this->setLimit(3);
        $this->giveOrders($busyWithTwo, 2);
        $this->giveOrders($busyWithOne, 1, 'الشعلان');
        $this->giveOrders($full, 3);
        CaptainAbsence::factory()->for($absent)->create(['recorded_by' => $this->staff->id]);

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/captains/selectable')
            ->assertOk()
            ->assertJsonPath('data.*.name', ['متاح', 'مشغول بواحد', 'مشغول باثنين', 'ممتلئ'])
            ->assertJsonPath('data.*.status', ['available', 'busy', 'busy', 'full'])
            ->assertJsonPath('data.*.selectable', [true, true, true, false])
            ->assertJsonPath('data.*.queue_position', [1, null, null, null])
            ->assertJsonPath('data.1.open_orders_count', 1)
            ->assertJsonPath('data.1.current_orders.0.address_text', 'الشعلان')
            ->assertJsonPath('data.0.id', $available->id);
    }

    #[Test]
    public function each_of_the_four_statuses_is_computed(): void
    {
        $this->setLimit(2);
        $available = Captain::factory()->create();
        $busy = Captain::factory()->create();
        $full = Captain::factory()->create();
        $absent = Captain::factory()->create();
        $this->giveOrders($busy, 1);
        $this->giveOrders($full, 2);
        CaptainAbsence::factory()->for($absent)->create(['recorded_by' => $this->staff->id]);

        $statuses = app(CaptainStatusService::class);
        $loaded = $statuses->withStatusData(Captain::query())->get()->keyBy('id');

        $this->assertSame('available', $statuses->status($loaded[$available->id])->value);
        $this->assertSame('busy', $statuses->status($loaded[$busy->id])->value);
        $this->assertSame('full', $statuses->status($loaded[$full->id])->value);
        $this->assertSame('absent', $statuses->status($loaded[$absent->id])->value);
    }

    #[Test]
    public function a_new_captain_waits_since_they_were_added(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 10:00', 'Asia/Damascus'));
        $new = Captain::factory()->create(['name' => 'جديد']);
        $freedLater = $this->captainFreedAt('تحرّر لاحقًا', '2026-12-02 11:00');

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/captains/selectable')
            ->assertJsonPath('data.*.id', [$new->id, $freedLater->id])
            ->assertJsonPath('data.0.waiting_since', '2026-12-02T10:00:00+03:00');
    }

    #[Test]
    public function a_captain_freed_of_the_last_open_order_joins_the_end_of_the_queue(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 15:00', 'Asia/Damascus'));
        $waiting = $this->captainFreedAt('ينتظر', '2026-12-02 14:00');
        $busy = Captain::factory()->create(['name' => 'كان مشغولًا', 'last_freed_at' => '2026-12-02 09:00']);
        $this->giveOrders($busy, 2);
        $statuses = app(CaptainStatusService::class);

        // One order closed, one still open: not freed yet.
        DB::table('orders')->where('captain_id', $busy->id)->limit(1)->update(['status' => 'DELIVERED']);
        $statuses->captainFreed($busy);
        $this->assertSame('2026-12-02 09:00:00', $busy->fresh()?->last_freed_at?->toDateTimeString());

        // The last one closed: freed now, after the captain who waited longer.
        DB::table('orders')->where('captain_id', $busy->id)->update(['status' => 'DELIVERED']);
        $statuses->captainFreed($busy);

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/captains/selectable')
            ->assertJsonPath('data.*.id', [$waiting->id, $busy->id])
            ->assertJsonPath('data.1.waiting_since', '2026-12-02T15:00:00+03:00');
    }

    #[Test]
    public function the_picker_uses_a_fixed_number_of_queries(): void
    {
        foreach (range(1, 3) as $i) {
            $this->giveOrders(Captain::factory()->create(), 1);
        }

        $count = $this->queriesFor('/api/v1/captains/selectable');

        foreach (range(1, 10) as $i) {
            $this->giveOrders(Captain::factory()->create(), 2);
            CaptainAbsence::factory()->for(Captain::factory()->create())->create(['recorded_by' => $this->staff->id]);
        }

        $this->assertSame($count, $this->queriesFor('/api/v1/captains/selectable'), 'N+1 in the picker');
        $this->assertSame($count, $this->queriesFor('/api/v1/captains'), 'N+1 in the list');
    }

    #[Test]
    public function the_full_list_numbers_the_queue_too(): void
    {
        $second = $this->captainFreedAt('ب', '2026-12-02 14:30');
        $first = $this->captainFreedAt('أ', '2026-12-02 14:00');

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/captains')
            ->assertJsonPath('data.*.id', [$first->id, $second->id]) // by name
            ->assertJsonPath('data.*.queue_position', [1, 2]);
    }

    private function queriesFor(string $uri): int
    {
        $this->actingAsClerkUser($this->staff); // the token is checked before counting

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAsClerkUser($this->staff)->getJson($uri)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function captainFreedAt(string $name, string $time): Captain
    {
        return Captain::factory()->create([
            'name' => $name,
            'last_freed_at' => Carbon::parse($time, 'Asia/Damascus'),
            'created_at' => Carbon::parse('2026-01-01', 'Asia/Damascus'),
        ]);
    }

    private function setLimit(int $limit): void
    {
        DB::table('settings')->updateOrInsert(['key' => 'max_open_orders_per_captain'], ['value' => json_encode($limit)]);
        app(SettingsService::class)->flush();
    }

    private function giveOrders(Captain $captain, int $count, string $address = 'المزة'): void
    {
        $customer = Customer::factory()->create();
        $addressModel = CustomerAddress::factory()->for($customer)->create(['text' => $address]);

        foreach (range(1, $count) as $i) {
            DB::table('orders')->insert([
                'number' => ++$this->orderNumber, 'customer_id' => $customer->id, 'address_id' => $addressModel->id,
                'customer_name' => $customer->name, 'customer_mobile' => $customer->mobile, 'address_text' => $address,
                'body' => 'طلب', 'fee' => 150, 'captain_id' => $captain->id, 'status' => 'CAPTAIN_WITH',
                'assigned_at' => now(), 'created_by' => $this->staff->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
}
