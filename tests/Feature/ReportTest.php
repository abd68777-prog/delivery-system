<?php

namespace Tests\Feature;

use App\Models\CancelReason;
use App\Models\Captain;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * The orders and cancellations reports (SRS §4.6, screen 11): admin only,
 * by work days (06:00), never calendar days.
 */
class ReportTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $admin;

    private Captain $ahmad;

    private Captain $samer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class); // work day starts 06:00
        $this->admin = User::factory()->admin()->linked()->create();
        $this->ahmad = Captain::factory()->create(['name' => 'أحمد']);
        $this->samer = Captain::factory()->create(['name' => 'سامر']);
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00', 'Asia/Damascus'));
    }

    #[Test]
    public function the_orders_report_sums_the_delivered_orders_per_captain(): void
    {
        $this->delivered($this->ahmad, '2026-12-03 10:00', fee: 150, share: 50);
        $this->delivered($this->ahmad, '2026-12-03 20:00', fee: 200, share: 75);
        $this->delivered($this->samer, '2026-12-03 11:00', fee: 300, share: 100);
        Order::factory()->withCaptain($this->samer)->create(['created_at' => $this->at('2026-12-03 12:00')]);
        Order::factory()->cancelled()->create(['created_at' => $this->at('2026-12-03 12:00')]);
        Order::factory()->create(['created_at' => $this->at('2026-12-03 12:00')]);

        $this->report('orders', ['from' => '2026-12-03', 'to' => '2026-12-03'])
            ->assertOk()
            ->assertExactJson(['data' => [
                'rows' => [
                    ['captain' => ['id' => $this->ahmad->id, 'name' => 'أحمد', 'mobile' => $this->ahmad->mobile], 'orders_count' => 2, 'fees_total' => 350, 'office_share_total' => 125],
                    ['captain' => ['id' => $this->samer->id, 'name' => 'سامر', 'mobile' => $this->samer->mobile], 'orders_count' => 1, 'fees_total' => 300, 'office_share_total' => 100],
                ],
                'totals' => ['orders_count' => 3, 'fees_total' => 650, 'office_share_total' => 225],
            ]]);

        $this->report('orders', ['captain_id' => $this->samer->id])
            ->assertOk()
            ->assertJsonPath('data.rows.*.captain.id', [$this->samer->id])
            ->assertJsonPath('data.totals.orders_count', 1);
    }

    #[Test]
    public function an_order_at_two_in_the_night_counts_for_the_work_day_before(): void
    {
        $this->delivered($this->ahmad, '2026-12-04 02:00', fee: 150, share: 50);
        $this->delivered($this->ahmad, '2026-12-04 06:00', fee: 200, share: 60);
        $this->delivered($this->ahmad, '2026-12-03 05:59:59', fee: 400, share: 90);

        $this->report('orders', ['from' => '2026-12-03', 'to' => '2026-12-03'])
            ->assertJsonPath('data.totals', ['orders_count' => 1, 'fees_total' => 150, 'office_share_total' => 50]);

        $this->report('orders', ['from' => '2026-12-04', 'to' => '2026-12-04'])
            ->assertJsonPath('data.totals', ['orders_count' => 1, 'fees_total' => 200, 'office_share_total' => 60]);

        $this->report('orders', ['from' => '2026-12-02', 'to' => '2026-12-02'])
            ->assertJsonPath('data.totals', ['orders_count' => 1, 'fees_total' => 400, 'office_share_total' => 90]);

        $this->report('orders', ['to' => '2026-12-03'])->assertJsonPath('data.totals.orders_count', 2);
        $this->report('orders', ['from' => '2026-12-03'])->assertJsonPath('data.totals.orders_count', 2);
    }

    #[Test]
    public function the_office_share_matches_what_the_accounting_screen_says_is_due(): void
    {
        $this->delivered($this->ahmad, '2026-11-20 10:00', fee: 150, share: 50);
        $this->delivered($this->ahmad, '2026-12-01 10:00', fee: 250, share: 80);
        $this->delivered($this->ahmad, '2026-12-04 03:00', fee: 100, share: 25);
        Order::factory()->withCaptain($this->ahmad)->create(['office_share' => 999]);

        $row = $this->report('orders', ['captain_id' => $this->ahmad->id])->assertOk()->json('data.rows.0');

        $this->actingAsClerkUser($this->admin)
            ->getJson("/api/v1/accounting/captains/{$this->ahmad->id}")
            ->assertOk()
            ->assertJsonPath('data.total_due', $row['office_share_total'])
            ->assertJsonPath('data.delivered_orders_count', $row['orders_count']);

        $this->assertSame(155, $row['office_share_total']);
    }

    #[Test]
    public function the_cancellations_report_counts_per_reason_the_most_frequent_first(): void
    {
        $customer = CancelReason::create(['text' => 'الزبون ألغى']);
        $late = CancelReason::create(['text' => 'تأخر الكابتن']);
        $old = CancelReason::create(['text' => 'سبب قديم', 'is_active' => false]);
        CancelReason::create(['text' => 'لم يُستخدم']);

        $this->cancelled($customer, '2026-12-03 09:00');
        $this->cancelled($late, '2026-12-03 10:00');
        $this->cancelled($late, '2026-12-04 02:30'); // work day 2026-12-03
        $this->cancelled($old, '2026-12-03 23:00');
        $this->cancelled($customer, '2026-12-04 07:00'); // the next work day
        $this->delivered($this->ahmad, '2026-12-03 12:00', fee: 150, share: 50);

        $this->report('cancellations', ['from' => '2026-12-03', 'to' => '2026-12-03'])
            ->assertOk()
            ->assertExactJson(['data' => [
                'rows' => [
                    ['cancel_reason' => ['id' => $late->id, 'text' => 'تأخر الكابتن', 'is_active' => true], 'count' => 2],
                    ['cancel_reason' => ['id' => $customer->id, 'text' => 'الزبون ألغى', 'is_active' => true], 'count' => 1],
                    ['cancel_reason' => ['id' => $old->id, 'text' => 'سبب قديم', 'is_active' => false], 'count' => 1],
                ],
                'total' => 4,
            ]]);
    }

    #[Test]
    public function an_empty_period_gives_empty_reports(): void
    {
        $this->report('orders', ['from' => '2026-12-01', 'to' => '2026-12-01'])
            ->assertOk()
            ->assertExactJson(['data' => ['rows' => [], 'totals' => ['orders_count' => 0, 'fees_total' => 0, 'office_share_total' => 0]]]);

        $this->report('cancellations', [])
            ->assertOk()
            ->assertExactJson(['data' => ['rows' => [], 'total' => 0]]);
    }

    #[Test]
    public function the_reports_are_for_the_admin_only(): void
    {
        $staff = User::factory()->linked()->create();

        foreach (['orders', 'cancellations'] as $report) {
            $this->actingAsClerkUser($staff)
                ->getJson("/api/v1/reports/{$report}")
                ->assertForbidden()
                ->assertJsonPath('code', 'FORBIDDEN');
        }
    }

    #[Test]
    public function the_reports_need_a_token(): void
    {
        $this->getJson('/api/v1/reports/orders')->assertUnauthorized();
        $this->getJson('/api/v1/reports/cancellations')->assertUnauthorized();
    }

    #[Test]
    public function the_period_must_be_valid_work_days(): void
    {
        $this->report('orders', ['from' => '2026-12-04', 'to' => '2026-12-03'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to'], 'errors');

        $this->report('cancellations', ['from' => '04/12/2026'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['from'], 'errors');
    }

    /**
     * @param  array<string, mixed>  $query
     * @return TestResponse<JsonResponse>
     */
    private function report(string $report, array $query): TestResponse
    {
        return $this->actingAsClerkUser($this->admin)
            ->getJson("/api/v1/reports/{$report}?".http_build_query($query));
    }

    private function delivered(Captain $captain, string $createdAt, int $fee, int $share): Order
    {
        return Order::factory()->delivered($captain)->create([
            'created_at' => $this->at($createdAt),
            'fee' => $fee,
            'office_share' => $share,
        ]);
    }

    private function cancelled(CancelReason $reason, string $createdAt): Order
    {
        return Order::factory()->cancelled()->create([
            'created_at' => $this->at($createdAt),
            'cancel_reason_id' => $reason->id,
        ]);
    }

    private function at(string $moment): Carbon
    {
        return Carbon::parse($moment, 'Asia/Damascus');
    }
}
