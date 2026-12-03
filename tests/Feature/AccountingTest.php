<?php

namespace Tests\Feature;

use App\Models\Captain;
use App\Models\CaptainPayment;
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
 * The captain's balance and the accounting screens (SRS §4.5).
 */
class AccountingTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class);
        $this->admin = User::factory()->admin()->linked()->create(['name' => 'المدير']);
        $this->staff = User::factory()->linked()->create();
    }

    #[Test]
    public function the_srs_example_word_for_word(): void
    {
        // 21 orders × 50 + 2 orders × 70 = 1,190.
        $captain = Captain::factory()->create(['name' => 'أحمد']);
        Order::factory()->count(21)->delivered($captain)->create(['office_share' => 50]);
        Order::factory()->count(2)->delivered($captain)->create(['office_share' => 70]);

        $this->assertAccount($captain, due: 1190, paid: 0, balance: 1190, count: 23);

        // Paid 700: 490 left.
        CaptainPayment::factory()->for($captain)->create(['amount' => 700, 'received_by' => $this->admin->id]);
        $this->assertAccount($captain, due: 1190, paid: 700, balance: 490, count: 23);

        // Then 4 more orders (200): 690.
        Order::factory()->count(4)->delivered($captain)->create(['office_share' => 50]);
        $this->assertAccount($captain, due: 1390, paid: 700, balance: 690, count: 27);
    }

    #[Test]
    public function only_delivered_orders_and_payments_that_are_not_cancelled_count(): void
    {
        $captain = Captain::factory()->create();
        Order::factory()->delivered($captain)->create(['office_share' => 100]);
        Order::factory()->withCaptain($captain)->create(['office_share' => 40]);       // still with the captain
        Order::factory()->withCaptain($captain)->cancelled()->create(['office_share' => 30]);
        CaptainPayment::factory()->for($captain)->create(['amount' => 60]);
        CaptainPayment::factory()->for($captain)->cancelled()->create(['amount' => 25]);

        $this->assertAccount($captain, due: 100, paid: 60, balance: 40, count: 1);
    }

    #[Test]
    public function a_zero_share_gives_a_zero_account(): void
    {
        $captain = Captain::factory()->create();
        Order::factory()->count(3)->delivered($captain)->create(['office_share' => 0]);

        $this->actingAsClerkUser($this->admin)
            ->getJson("/api/v1/accounting/captains/{$captain->id}")
            ->assertOk()
            ->assertJsonPath('data.total_due', 0)
            ->assertJsonPath('data.balance', 0)
            ->assertJsonPath('data.suggested_payment', 0)
            ->assertJsonPath('data.delivered_orders_count', 3)
            ->assertJsonPath('data.payments', []);
    }

    #[Test]
    public function the_list_keeps_a_deactivated_captain_only_while_there_is_a_balance(): void
    {
        $active = Captain::factory()->create(['name' => 'ب نشط']);
        $owing = Captain::factory()->create(['name' => 'أ موقوف عليه رصيد', 'is_active' => false]);
        $settled = Captain::factory()->create(['name' => 'ج موقوف مسدد', 'is_active' => false]);
        Order::factory()->delivered($owing)->create(['office_share' => 80]);
        Order::factory()->delivered($settled)->create(['office_share' => 80]);
        CaptainPayment::factory()->for($settled)->create(['amount' => 80]);

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/accounting/captains')
            ->assertOk()
            ->assertJsonPath('data.*.captain.id', [$active->id, $owing->id])
            ->assertJsonPath('data.*.is_active', [true, false])
            ->assertJsonPath('data.*.balance', [0, 80])
            ->assertJsonPath('data.0.captain', ['id' => $active->id, 'name' => 'ب نشط', 'mobile' => $active->mobile]);
    }

    #[Test]
    public function the_list_runs_the_same_number_of_queries_for_2_or_20_captains(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAsClerkUser($this->admin)->getJson('/api/v1/accounting/captains')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        foreach (Captain::factory()->count(2)->create() as $captain) {
            Order::factory()->delivered($captain)->create(['office_share' => 50]);
        }
        $few = $count();

        foreach (Captain::factory()->count(18)->create() as $captain) {
            Order::factory()->count(2)->delivered($captain)->create(['office_share' => 50]);
            CaptainPayment::factory()->for($captain)->create(['amount' => 30]);
        }

        $this->assertSame($few, $count());
    }

    #[Test]
    public function the_account_lists_the_payments_newest_first_with_cancelled_ones_struck(): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $captain = Captain::factory()->create();
        $first = CaptainPayment::factory()->for($captain)->create(['amount' => 100, 'received_by' => $this->admin->id, 'note' => 'نقدًا']);
        Order::factory()->count(2)->delivered($captain)->create(['office_share' => 150, 'locked_by_payment_id' => $first->id]);

        Carbon::setTestNow('2026-12-02 12:00:00');
        $second = CaptainPayment::factory()->for($captain)->cancelled($this->admin)->create(['amount' => 50, 'received_by' => $this->admin->id]);

        $this->actingAsClerkUser($this->admin)
            ->getJson("/api/v1/accounting/captains/{$captain->id}")
            ->assertOk()
            ->assertJsonPath('data.balance', 200)
            ->assertJsonPath('data.suggested_payment', 200)
            ->assertJsonPath('data.payments.*.id', [$second->id, $first->id])
            ->assertJsonPath('data.payments.0.is_cancelled', true)
            ->assertJsonPath('data.payments.0.cancelled_by', ['id' => $this->admin->id, 'name' => 'المدير'])
            ->assertJsonPath('data.payments.0.cancelled_at', '2026-12-02T12:00:00+03:00')
            ->assertJsonPath('data.payments.1.amount', 100)
            ->assertJsonPath('data.payments.1.note', 'نقدًا')
            ->assertJsonPath('data.payments.1.paid_at', '2026-12-02T10:00:00+03:00')
            ->assertJsonPath('data.payments.1.locked_orders_count', 2)
            ->assertJsonPath('data.payments.1.is_cancelled', false)
            ->assertJsonPath('data.payments.1.received_by.name', 'المدير')
            ->assertJsonPath('data.payments.1.captain.id', $captain->id);
    }

    #[Test]
    public function staff_are_refused(): void
    {
        $captain = Captain::factory()->create();

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/accounting/captains')
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->actingAsClerkUser($this->staff)
            ->getJson("/api/v1/accounting/captains/{$captain->id}")
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    }

    #[Test]
    public function an_unknown_captain_is_404(): void
    {
        $this->actingAsClerkUser($this->admin)->getJson('/api/v1/accounting/captains/999')->assertNotFound();
    }

    #[Test]
    public function the_balance_shows_in_the_captains_list_and_file_for_the_admin_only(): void
    {
        $captain = Captain::factory()->create();
        Order::factory()->delivered($captain)->create(['office_share' => 75]);

        $this->actingAsClerkUser($this->admin)->getJson('/api/v1/captains')->assertJsonPath('data.0.balance', 75);
        $this->actingAsClerkUser($this->admin)->getJson("/api/v1/captains/{$captain->id}")->assertJsonPath('data.balance', 75);

        $this->actingAsClerkUser($this->staff)->getJson('/api/v1/captains')->assertOk()->assertJsonMissingPath('data.0.balance');
        $this->actingAsClerkUser($this->staff)->getJson("/api/v1/captains/{$captain->id}")->assertOk()->assertJsonMissingPath('data.balance');
    }

    private function assertAccount(Captain $captain, int $due, int $paid, int $balance, int $count): void
    {
        $this->actingAsClerkUser($this->admin)
            ->getJson("/api/v1/accounting/captains/{$captain->id}")
            ->assertOk()
            ->assertJsonPath('data.total_due', $due)
            ->assertJsonPath('data.total_paid', $paid)
            ->assertJsonPath('data.balance', $balance)
            ->assertJsonPath('data.suggested_payment', $balance)
            ->assertJsonPath('data.delivered_orders_count', $count);

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/accounting/captains')
            ->assertJsonPath('data.0.balance', $balance)
            ->assertJsonPath('data.0.total_due', $due);
    }
}
