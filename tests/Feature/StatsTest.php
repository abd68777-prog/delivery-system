<?php

namespace Tests\Feature;

use App\Models\Area;
use App\Models\Captain;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * The admin's statistics page (GET /stats): a period of work days compared
 * with the one before, the busiest customers, areas, hours and captains.
 */
class StatsTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $admin;

    private Captain $ahmad;

    private Captain $samer;

    private Customer $abu;

    private Customer $um;

    private Customer $new;

    private Area $mazzeh;

    private Area $shaalan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class); // work day starts 06:00
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00', 'Asia/Damascus'));

        $this->admin = User::factory()->admin()->linked()->create();
        $this->ahmad = Captain::factory()->create(['name' => 'أحمد', 'mobile' => '0944111111']);
        $this->samer = Captain::factory()->create(['name' => 'سامر', 'mobile' => '0944222222']);
        Captain::factory()->inactive()->create();

        $this->abu = Customer::factory()->create(['name' => 'أبو أحمد', 'mobile' => '0955111111', 'created_at' => $this->at('2026-11-01 10:00')]);
        $this->um = Customer::factory()->create(['name' => 'أم سامي', 'mobile' => '0955222222', 'created_at' => $this->at('2026-11-01 10:00')]);
        $this->new = Customer::factory()->create(['name' => 'زبون جديد', 'mobile' => '0955333333', 'created_at' => $this->at('2026-12-03 09:00')]);

        $this->mazzeh = Area::create(['name' => 'المزة']);
        $this->shaalan = Area::create(['name' => 'الشعلان']);
    }

    #[Test]
    public function the_period_is_counted_and_compared_with_the_one_before(): void
    {
        $this->seedOrders();

        $data = $this->stats(['from' => '2026-12-03', 'to' => '2026-12-04']);

        $this->assertSame(['from' => '2026-12-03', 'to' => '2026-12-04', 'days' => 2, 'previous_from' => '2026-12-01', 'previous_to' => '2026-12-02'], $data['period']);

        $this->assertSame([
            'total' => 5,
            'delivered' => 3,
            'cancelled' => 1,
            'open' => 1,
            'cancel_rate' => 20,
            'fees_total' => 650,
            'office_share_total' => 225,
            'avg_fee' => 217,          // 650 / 3
            'avg_wait_minutes' => 12,  // (5 + 10 + 20) / 3
            'avg_delivery_minutes' => 37, // (30 + 20 + 60) / 3
            'previous' => [
                'total' => 1,
                'delivered' => 1,
                'cancelled' => 0,
                'open' => 0,
                'cancel_rate' => 0,
                'fees_total' => 100,
                'office_share_total' => 10,
                'avg_fee' => 100,
                'avg_wait_minutes' => 0,
                'avg_delivery_minutes' => 30,
            ],
        ], $data['orders']);
    }

    #[Test]
    public function every_work_day_and_hour_is_listed_the_empty_ones_with_zeros(): void
    {
        $this->seedOrders();

        $data = $this->stats(['from' => '2026-12-02', 'to' => '2026-12-04']);

        // The order at 02:00 on the 4th belongs to the work day of the 3rd.
        $this->assertSame([
            ['work_day' => '2026-12-02', 'orders' => 1, 'delivered' => 1, 'cancelled' => 0],
            ['work_day' => '2026-12-03', 'orders' => 3, 'delivered' => 2, 'cancelled' => 0],
            ['work_day' => '2026-12-04', 'orders' => 2, 'delivered' => 1, 'cancelled' => 1],
        ], $data['daily']);

        $this->assertCount(24, $data['hourly']);
        $this->assertSame(['hour' => 0, 'orders' => 0], $data['hourly'][0]);
        $this->assertSame(['hour' => 2, 'orders' => 1], $data['hourly'][2]);
        $this->assertSame(['hour' => 9, 'orders' => 1], $data['hourly'][9]);
        $this->assertSame(['hour' => 10, 'orders' => 3], $data['hourly'][10]);
        $this->assertSame(['hour' => 11, 'orders' => 1], $data['hourly'][11]);
        $this->assertSame(6, array_sum(array_column($data['hourly'], 'orders')));
    }

    #[Test]
    public function customers_and_areas_are_ranked_by_orders_not_cancelled(): void
    {
        $this->seedOrders();

        $data = $this->stats(['from' => '2026-12-03', 'to' => '2026-12-04']);

        $this->assertSame([
            ['customer' => ['id' => $this->new->id, 'name' => 'زبون جديد', 'mobile' => '0955333333'], 'orders' => 2, 'fees_total' => 350],
            ['customer' => ['id' => $this->abu->id, 'name' => 'أبو أحمد', 'mobile' => '0955111111'], 'orders' => 1, 'fees_total' => 300],
            ['customer' => ['id' => $this->um->id, 'name' => 'أم سامي', 'mobile' => '0955222222'], 'orders' => 1, 'fees_total' => 150],
        ], $data['top_customers']);

        $this->assertSame([
            ['area' => ['id' => $this->mazzeh->id, 'name' => 'المزة'], 'orders' => 2, 'share' => 50],
            ['area' => null, 'orders' => 1, 'share' => 25],
            ['area' => ['id' => $this->shaalan->id, 'name' => 'الشعلان'], 'orders' => 1, 'share' => 25],
        ], $data['areas']);

        $this->assertSame(['new' => 1, 'active' => 3, 'returning' => 1], $data['customers']);
    }

    #[Test]
    public function captains_are_counted_now_and_ranked_by_deliveries(): void
    {
        $this->seedOrders();
        Order::factory()->withCaptain($this->samer)->create(['created_at' => $this->at('2026-11-20 10:00')]);

        $data = $this->stats(['from' => '2026-12-03', 'to' => '2026-12-04']);

        $this->assertSame(['total' => 3, 'active' => 2, 'inactive' => 1, 'available' => 1, 'busy' => 1, 'full' => 0, 'absent' => 0], $data['captains']['counts']);

        $this->assertSame([
            ['captain' => ['id' => $this->ahmad->id, 'name' => 'أحمد', 'mobile' => '0944111111'], 'delivered' => 2, 'fees_total' => 350, 'avg_delivery_minutes' => 25],
            ['captain' => ['id' => $this->samer->id, 'name' => 'سامر', 'mobile' => '0944222222'], 'delivered' => 1, 'fees_total' => 300, 'avg_delivery_minutes' => 60],
        ], $data['captains']['top']);
    }

    #[Test]
    public function the_default_period_is_the_last_thirty_work_days(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-04 03:00', 'Asia/Damascus')); // still the work day of the 3rd

        $data = $this->stats([]);

        $this->assertSame(['from' => '2026-11-04', 'to' => '2026-12-03', 'days' => 30, 'previous_from' => '2026-10-05', 'previous_to' => '2026-11-03'], $data['period']);
        $this->assertCount(30, $data['daily']);
        $this->assertSame(0, $data['orders']['total']);
        $this->assertSame([], $data['top_customers']);
        $this->assertSame([], $data['areas']);
    }

    #[Test]
    public function the_queries_do_not_grow_with_the_data(): void
    {
        $this->seedOrders();
        $few = $this->countQueries();

        foreach (range(1, 15) as $i) {
            $customer = Customer::factory()->create();
            Order::factory()->delivered(Captain::factory()->create())->create([
                'customer_id' => $customer->id,
                'area_id' => Area::create(['name' => "منطقة {$i}"])->id,
                'created_at' => $this->at('2026-12-03 1'.($i % 10).':00'),
            ]);
        }

        $this->assertSame($few, $this->countQueries());
    }

    #[Test]
    public function only_the_admin_sees_the_statistics(): void
    {
        $this->actingAsClerkUser(User::factory()->linked()->create())
            ->getJson('/api/v1/stats')
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/stats?from=2026-12-04&to=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonPath('errors.to.0', 'تاريخ النهاية يجب أن يكون نفس تاريخ البداية أو بعده.');
    }

    #[Test]
    public function the_period_is_at_most_a_year(): void
    {
        $this->assertCount(366, $this->stats(['from' => '2025-12-04', 'to' => '2026-12-04'])['daily']);

        foreach ([['from' => '2025-12-03', 'to' => '2026-12-04'], ['from' => '0001-01-01', 'to' => '9999-12-31'], ['from' => '2024-01-01']] as $query) {
            $this->actingAsClerkUser($this->admin)
                ->getJson('/api/v1/stats?'.http_build_query($query))
                ->assertUnprocessable()
                ->assertJsonPath('errors.to.0', 'فترة الإحصائيات أطول من 366 يومًا. اختر فترة سنة أو أقل.');
        }
    }

    #[Test]
    public function the_statistics_need_a_token(): void
    {
        $this->getJson('/api/v1/stats')->assertUnauthorized();
    }

    /**
     * Five orders in the period 2026-12-03..04, one in the period before,
     * and one older.
     */
    private function seedOrders(): void
    {
        $this->order($this->new, $this->mazzeh, '2026-12-03 10:00', delivered: $this->ahmad, waited: 5, took: 30, fee: 150, share: 50);
        $this->order($this->new, $this->mazzeh, '2026-12-04 02:00', delivered: $this->ahmad, waited: 10, took: 20, fee: 200, share: 75);
        $this->order($this->abu, null, '2026-12-04 10:00', delivered: $this->samer, waited: 20, took: 60, fee: 300, share: 100);
        Order::factory()->cancelled()->create(['customer_id' => $this->abu->id, 'area_id' => $this->shaalan->id, 'created_at' => $this->at('2026-12-04 11:00')]);
        Order::factory()->create(['customer_id' => $this->um->id, 'area_id' => $this->shaalan->id, 'created_at' => $this->at('2026-12-03 10:30')]);

        $this->order($this->um, null, '2026-12-02 09:00', delivered: $this->samer, waited: 0, took: 30, fee: 100, share: 10);
        $this->order($this->um, null, '2026-11-20 09:00', delivered: $this->samer, waited: 0, took: 30, fee: 999, share: 999);
    }

    private function order(Customer $customer, ?Area $area, string $createdAt, Captain $delivered, int $waited, int $took, int $fee, int $share): void
    {
        $created = $this->at($createdAt);

        Order::factory()->delivered($delivered)->create([
            'customer_id' => $customer->id,
            'area_id' => $area?->id,
            'fee' => $fee,
            'office_share' => $share,
            'created_at' => $created,
            'assigned_at' => $created->copy()->addMinutes($waited),
            'closed_at' => $created->copy()->addMinutes($waited + $took),
        ]);
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function stats(array $query): array
    {
        return $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/stats?'.http_build_query($query))
            ->assertOk()
            ->json('data');
    }

    private function countQueries(): int
    {
        $this->stats(['from' => '2026-12-03', 'to' => '2026-12-04']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->stats(['from' => '2026-12-03', 'to' => '2026-12-04']);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    private function at(string $moment): Carbon
    {
        return Carbon::parse($moment, 'Asia/Damascus');
    }
}
