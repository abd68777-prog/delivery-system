<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Models\ActivityLog;
use App\Models\Captain;
use App\Models\CaptainAbsence;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\User;
use App\Services\SettingsService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * Creating an order (SRS §2.1, §2.2, §2.7, §2.8, §4.4, §7, screen 03).
 */
class OrderCreationTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $staff;

    private Customer $customer;

    private CustomerAddress $address;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class); // default fee 150, share 0, limit 2
        $this->staff = User::factory()->linked()->create(['name' => 'الموظف']);
        $this->customer = Customer::factory()->create(['name' => 'أبو أحمد', 'mobile' => '0944123456']);
        $this->address = CustomerAddress::factory()->for($this->customer)->create(['text' => 'المزة، بناية 4']);
    }

    #[Test]
    public function an_order_without_a_captain_waits_with_the_default_fee(): void
    {
        $this->createOrder(['notes' => 'بسرعة'])
            ->assertCreated()
            ->assertJson(['data' => [
                'number' => 1,
                'status' => 'NEW',
                'customer_id' => $this->customer->id,
                'customer_name' => 'أبو أحمد',
                'customer_mobile' => '0944123456',
                'address_text' => 'المزة، بناية 4',
                'body' => "- 2 كيلو بندورة\n- ربطة خبز",
                'notes' => 'بسرعة',
                'fee' => 150,
                'fee_modified' => false,
                'captain' => null,
                'delivery_method' => 'print',
                'created_by' => ['id' => $this->staff->id, 'name' => 'الموظف'],
                'status_history' => [['event' => 'created', 'from_status' => null, 'to_status' => 'NEW']],
                'actions' => ['assign' => true, 'deliver' => false, 'cancel' => false, 'edit' => true],
            ]])
            ->assertJsonMissingPath('data.office_share'); // admin only
    }

    #[Test]
    public function the_admin_sees_the_office_share_fixed_on_the_order(): void
    {
        $this->setSetting('default_office_share', 30);
        $admin = User::factory()->admin()->linked()->create();

        $this->createOrder([], $admin)
            ->assertCreated()
            ->assertJsonPath('data.office_share', 30)
            ->assertJsonPath('data.actions.cancel', true);

        // Changing the settings later does not touch the saved order.
        $this->setSetting('default_office_share', 50);
        $this->setSetting('default_fee', 300);
        $order = Order::query()->sole();
        $this->assertSame(30, $order->office_share);
        $this->assertSame(150, $order->fee);
    }

    #[Test]
    public function the_office_share_is_a_percentage_of_the_fee_rounded_to_the_nearest_pound(): void
    {
        $this->setSetting('office_share_mode', 'percent');
        $this->setSetting('office_share_percent', 10);
        $this->setSetting('default_office_share', 999); // not used in percent mode
        $admin = User::factory()->admin()->linked()->create();

        $this->createOrder(['fee' => 2345], $admin)
            ->assertCreated()
            ->assertJsonPath('data.office_share', 235) // 234.5
            ->assertJsonPath('data.share_percent', 10)
            ->assertJsonPath('data.share_modified', false);

        $this->createOrder(['fee' => 2344], $admin)->assertJsonPath('data.office_share', 234); // 234.4
        $this->createOrder([], $admin)->assertJsonPath('data.office_share', 15); // the default fee, 150

        // A later change to the settings does not touch the saved orders.
        $this->setSetting('office_share_percent', 20);
        $this->setSetting('office_share_mode', 'fixed');
        $first = Order::query()->where('fee', 2345)->sole();
        $this->assertSame(235, $first->office_share);
        $this->assertSame(10, $first->share_percent);
    }

    #[Test]
    public function staff_never_sees_the_share_percentage(): void
    {
        $this->setSetting('office_share_mode', 'percent');

        $this->createOrder()
            ->assertCreated()
            ->assertJsonMissingPath('data.office_share')
            ->assertJsonMissingPath('data.share_percent');

        $this->assertSame(15, Order::query()->sole()->office_share);
    }

    #[Test]
    public function a_fixed_share_keeps_no_percentage(): void
    {
        $this->setSetting('default_office_share', 30);
        $admin = User::factory()->admin()->linked()->create();

        $this->createOrder(['fee' => 1000], $admin)
            ->assertCreated()
            ->assertJsonPath('data.office_share', 30)
            ->assertJsonPath('data.share_percent', null);
    }

    #[Test]
    public function a_different_fee_marks_the_order_fee_modified(): void
    {
        $this->createOrder(['fee' => 200])
            ->assertCreated()
            ->assertJsonPath('data.fee', 200)
            ->assertJsonPath('data.fee_modified', true);
    }

    #[Test]
    public function a_fee_below_the_office_share_is_refused(): void
    {
        $this->setSetting('default_office_share', 100);

        $this->createOrder(['fee' => 50])
            ->assertConflict()
            ->assertExactJson([
                'message' => 'حصة المكتب أكبر من الأجرة.',
                'code' => 'SHARE_GREATER_THAN_FEE',
                'context' => ['fee' => 50, 'office_share' => 100],
            ]);

        $this->assertSame(0, Order::query()->count());
    }

    #[Test]
    public function an_order_given_to_an_available_captain_is_with_him_and_printed(): void
    {
        $captain = Captain::factory()->create(['name' => 'أحمد']);

        $this->createOrder(['captain_id' => $captain->id])
            ->assertCreated()
            ->assertJsonPath('data.status', 'CAPTAIN_WITH')
            ->assertJsonPath('data.captain.name', 'أحمد')
            ->assertJsonPath('data.delivery_method', 'print')
            ->assertJsonPath('data.actions.deliver', true)
            ->assertJsonPath('data.actions.print', true);
    }

    #[Test]
    public function a_busy_captain_needs_a_confirmation_then_the_invoice_goes_on_whatsapp(): void
    {
        $captain = Captain::factory()->create();
        Order::factory()->withCaptain($captain)->create(['number' => 900, 'address_text' => 'حي الميدان']);

        $this->createOrder(['captain_id' => $captain->id])
            ->assertConflict()
            ->assertExactJson([
                'message' => 'معه طلب إلى حي الميدان، إضافة طلب ثانٍ؟',
                'code' => 'CAPTAIN_BUSY_CONFIRM_REQUIRED',
                'context' => [
                    'captain_id' => $captain->id,
                    'open_orders' => 1,
                    'current_orders' => [['number' => 900, 'address_text' => 'حي الميدان']],
                ],
            ]);

        $this->createOrder(['captain_id' => $captain->id, 'confirm_busy' => true])
            ->assertCreated()
            ->assertJsonPath('data.delivery_method', 'whatsapp');
    }

    #[Test]
    public function the_employee_can_choose_the_delivery_method(): void
    {
        $captain = Captain::factory()->create();

        $this->createOrder(['captain_id' => $captain->id, 'delivery_method' => 'whatsapp'])
            ->assertCreated()
            ->assertJsonPath('data.delivery_method', 'whatsapp');
    }

    #[Test]
    public function a_full_absent_or_inactive_captain_is_refused_and_nothing_is_saved(): void
    {
        $full = Captain::factory()->create();
        Order::factory()->withCaptain($full)->count(2)->create();
        $absent = Captain::factory()->create();
        CaptainAbsence::factory()->for($absent)->create(['recorded_by' => $this->staff->id]);
        $inactive = Captain::factory()->inactive()->create();
        $before = Order::query()->count();

        $this->createOrder(['captain_id' => $full->id, 'confirm_busy' => true])
            ->assertConflict()
            ->assertJsonPath('code', 'CAPTAIN_LIMIT_REACHED')
            ->assertJsonPath('context.max_open_orders', 2);
        $this->createOrder(['captain_id' => $absent->id])->assertConflict()->assertJsonPath('code', 'CAPTAIN_ABSENT');
        $this->createOrder(['captain_id' => $inactive->id])->assertConflict()->assertJsonPath('code', 'CAPTAIN_INACTIVE');

        $this->assertSame($before, Order::query()->count());
        $this->assertSame(0, ActivityLog::query()->count());
    }

    #[Test]
    public function the_number_is_sequential_without_gaps_after_a_refused_order(): void
    {
        $captain = Captain::factory()->create();
        // Orders that existed before the counter: numbering continues after them.
        Order::factory()->withCaptain($captain)->create(['number' => 1000]);
        Order::factory()->withCaptain($captain)->create(['number' => 1001]);

        $this->createOrder()->assertJsonPath('data.number', 1002);
        $this->createOrder(['captain_id' => $captain->id, 'confirm_busy' => true])->assertConflict(); // full: number given back
        $this->createOrder()->assertJsonPath('data.number', 1003);
    }

    #[Test]
    public function the_same_client_uuid_returns_the_same_order(): void
    {
        $uuid = (string) Str::uuid();

        $id = $this->createOrder(['client_uuid' => $uuid])->assertCreated()->json('data.id');

        $this->createOrder(['client_uuid' => $uuid, 'body' => 'نص آخر'])
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.body', "- 2 كيلو بندورة\n- ربطة خبز");

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, ActivityLog::query()->where('event', ActivityEvent::Created)->count());
    }

    #[Test]
    public function a_refused_order_leaves_its_client_uuid_free_for_the_retry(): void
    {
        $uuid = (string) Str::uuid();
        $captain = Captain::factory()->create();
        Order::factory()->withCaptain($captain)->create();

        $this->createOrder(['client_uuid' => $uuid, 'captain_id' => $captain->id])->assertConflict();
        $this->createOrder(['client_uuid' => $uuid, 'captain_id' => $captain->id, 'confirm_busy' => true])->assertCreated();
    }

    #[Test]
    public function the_order_keeps_its_copy_when_the_customer_changes_later(): void
    {
        $this->createOrder()->assertCreated();

        $this->customer->update(['name' => 'أحمد الجديد', 'mobile' => '0955111222']);
        $this->address->update(['text' => 'كفرسوسة']);

        $order = Order::query()->sole();
        $this->assertSame('أبو أحمد', $order->customer_name);
        $this->assertSame('0944123456', $order->customer_mobile);
        $this->assertSame('المزة، بناية 4', $order->address_text);
    }

    #[Test]
    public function the_address_moves_to_the_top_and_the_creation_is_logged(): void
    {
        Carbon::setTestNow('2026-12-02 15:00:00');

        $this->createOrder()->assertCreated();

        $this->assertSame('2026-12-02 15:00:00', $this->address->fresh()?->last_used_at?->toDateTimeString());
        $log = ActivityLog::query()->sole();
        $this->assertSame(ActivityEvent::Created, $log->event);
        $this->assertSame(1, $log->order_number);
        $this->assertSame($this->staff->id, $log->user_id);
    }

    #[Test]
    public function the_address_must_be_a_visible_address_of_the_customer(): void
    {
        $other = CustomerAddress::factory()->create();
        $hidden = CustomerAddress::factory()->for($this->customer)->hidden()->create();

        foreach ([$other, $hidden] as $address) {
            $this->createOrder(['address_id' => $address->id])
                ->assertUnprocessable()
                ->assertJsonPath('errors.address_id.0', 'اختر عنوانًا ظاهرًا من عناوين هذا الزبون.');
        }
    }

    #[Test]
    public function the_body_and_client_uuid_are_required(): void
    {
        $this->createOrder(['body' => '  ', 'client_uuid' => 'abc'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.body.0', 'حقل نص الطلب مطلوب.')
            ->assertJsonValidationErrors(['client_uuid'], 'errors');
    }

    #[Test]
    public function saving_takes_under_two_seconds(): void
    {
        $captain = Captain::factory()->create();

        $started = hrtime(true);
        $this->createOrder(['captain_id' => $captain->id])->assertCreated();
        $ms = (hrtime(true) - $started) / 1_000_000;

        $this->assertLessThan(2000, $ms, "Saving took {$ms} ms");
    }

    #[Test]
    public function orders_need_sign_in(): void
    {
        $this->postJson('/api/v1/orders', [])->assertUnauthorized();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return TestResponse<JsonResponse>
     */
    private function createOrder(array $overrides = [], ?User $as = null): TestResponse
    {
        return $this->actingAsClerkUser($as ?? $this->staff)->postJson('/api/v1/orders', $overrides + [
            'client_uuid' => (string) Str::uuid(),
            'customer_id' => $this->customer->id,
            'address_id' => $this->address->id,
            'body' => "- 2 كيلو بندورة\n- ربطة خبز",
        ]);
    }

    private function setSetting(string $key, mixed $value): void
    {
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value)]);
        app(SettingsService::class)->flush();
    }
}
