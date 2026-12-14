<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Models\ActivityLog;
use App\Models\Captain;
use App\Models\CustomerAddress;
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
 * Editing an order, its fee and its office share (SRS §2.5, §4.4, §4.5 lock, §6 05).
 */
class OrderEditTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $staff;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class);
        $this->staff = User::factory()->linked()->create(['name' => 'سامر']);
        $this->admin = User::factory()->admin()->linked()->create();
        Carbon::setTestNow('2026-12-02 14:30:00');
    }

    #[Test]
    public function staff_edits_the_text_notes_and_fee_and_only_the_changes_are_logged(): void
    {
        $order = Order::factory()->create(['fee' => 150, 'office_share' => 50, 'notes' => null]);

        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$order->id}", [
                'updated_at' => '2026-12-02T14:30:00+03:00',
                'body' => ' ربطة خبز ',
                'notes' => 'الطابق الثالث',
                'fee' => 200,
            ])
            ->assertOk()
            ->assertJsonPath('data.body', 'ربطة خبز')
            ->assertJsonPath('data.notes', 'الطابق الثالث')
            ->assertJsonPath('data.fee', 200)
            ->assertJsonPath('data.fee_modified', true)
            ->assertJsonPath('data.share_modified', false)
            ->assertJsonPath('meta.needs_reprint', false);

        $this->assertSame(50, $order->fresh()?->office_share); // raising the fee never raises the share

        $log = ActivityLog::query()->where('event', ActivityEvent::Updated)->sole();
        $this->assertSame(['body', 'fee', 'fee_modified', 'notes'], collect($log->after)->keys()->sort()->values()->all());
        $this->assertSame(150, $log->before['fee'] ?? null);
    }

    #[Test]
    public function an_edit_on_an_order_with_a_captain_asks_for_a_reprint(): void
    {
        $order = Order::factory()->withCaptain()->create();

        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$order->id}", ['updated_at' => '2026-12-02T14:30:00+03:00', 'notes' => 'جديد'])
            ->assertOk()
            ->assertJsonPath('meta.needs_reprint', true);

        // Nothing changed: nothing to reprint, nothing logged.
        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$order->id}", ['updated_at' => '2026-12-02T14:30:00+03:00', 'notes' => 'جديد'])
            ->assertOk()
            ->assertJsonPath('meta.needs_reprint', false);

        $this->assertSame(1, ActivityLog::query()->where('event', ActivityEvent::Updated)->count());
    }

    #[Test]
    public function a_new_address_is_copied_on_the_order(): void
    {
        $order = Order::factory()->create();
        $address = CustomerAddress::factory()->create(['customer_id' => $order->customer_id, 'text' => 'المزة، بناية 4']);
        $other = CustomerAddress::factory()->create(); // another customer's
        $hidden = CustomerAddress::factory()->hidden()->create(['customer_id' => $order->customer_id]);

        foreach ([$other, $hidden] as $refused) {
            $this->actingAsClerkUser($this->staff)
                ->patchJson("/api/v1/orders/{$order->id}", ['updated_at' => '2026-12-02T14:30:00+03:00', 'address_id' => $refused->id])
                ->assertUnprocessable()
                ->assertJsonPath('errors.address_id.0', 'اختر عنوانًا ظاهرًا من عناوين هذا الزبون.');
        }

        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$order->id}", ['updated_at' => '2026-12-02T14:30:00+03:00', 'address_id' => $address->id])
            ->assertOk()
            ->assertJsonPath('data.address_id', $address->id)
            ->assertJsonPath('data.address_text', 'المزة، بناية 4');

        $this->assertNotNull($address->fresh()?->last_used_at);
    }

    #[Test]
    public function a_fee_below_the_office_share_is_refused(): void
    {
        $order = Order::factory()->create(['fee' => 150, 'office_share' => 50]);

        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$order->id}", ['updated_at' => '2026-12-02T14:30:00+03:00', 'fee' => 30, 'notes' => 'لا يُحفظ'])
            ->assertConflict()
            ->assertExactJson([
                'message' => 'حصة المكتب أكبر من الأجرة.',
                'code' => 'SHARE_GREATER_THAN_FEE',
                'context' => ['fee' => 30, 'office_share' => 50],
            ]);

        $order->refresh();
        $this->assertSame(150, $order->fee);
        $this->assertNull($order->notes);
    }

    #[Test]
    public function a_final_order_cannot_be_edited(): void
    {
        foreach ([Order::factory()->delivered()->create(), Order::factory()->cancelled()->create()] as $order) {
            $this->actingAsClerkUser($this->admin)
                ->patchJson("/api/v1/orders/{$order->id}", ['updated_at' => '2026-12-02T14:30:00+03:00', 'body' => 'تعديل'])
                ->assertConflict()
                ->assertJsonPath('code', 'ORDER_FINAL')
                ->assertJsonPath('message', 'الطلب في حالة نهائية ولا يُعدَّل.')
                ->assertJsonPath('context.status', $order->status->value);
        }
    }

    #[Test]
    public function an_edit_made_after_the_client_read_the_order_is_refused_as_stale(): void
    {
        $order = Order::factory()->create();
        ActivityLog::query()->insert([
            'entity_type' => 'order', 'entity_id' => $order->id, 'event' => 'assigned',
            'user_id' => $this->staff->id, 'created_at' => now(),
        ]);

        // Device A read the order at 14:30; device B edited it at 14:31.
        Carbon::setTestNow('2026-12-02 14:31:00');
        $order->forceFill(['notes' => 'من جهاز آخر'])->save();

        $this->actingAsClerkUser($this->admin)
            ->patchJson("/api/v1/orders/{$order->id}", ['updated_at' => '2026-12-02T14:30:00+03:00', 'body' => 'تعديل قديم'])
            ->assertConflict()
            ->assertExactJson([
                'message' => 'عُدّل الطلب من جهاز آخر، حدّث الصفحة ثم أعد المحاولة.',
                'code' => 'STALE_ORDER',
                'context' => [
                    'current_updated_at' => '2026-12-02T14:31:00+03:00',
                    'updated_by' => ['id' => $this->staff->id, 'name' => 'سامر'],
                ],
            ]);

        $this->assertNotSame('تعديل قديم', $order->fresh()?->body);
    }

    #[Test]
    public function updated_at_is_required(): void
    {
        $order = Order::factory()->create();

        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$order->id}", ['body' => 'تعديل'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['updated_at']);

        $this->actingAsClerkUser($this->admin)
            ->patchJson("/api/v1/orders/{$order->id}/office-share", ['office_share' => 10])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['updated_at']);
    }

    #[Test]
    public function a_share_taken_as_a_percentage_follows_the_new_fee(): void
    {
        $order = Order::factory()->create(['fee' => 5000, 'office_share' => 500, 'share_percent' => 10]);

        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$order->id}", ['updated_at' => '2026-12-02T14:30:00+03:00', 'fee' => 6005])
            ->assertOk()
            ->assertJsonPath('data.fee', 6005)
            ->assertJsonPath('data.share_modified', false)
            ->assertJsonMissingPath('data.office_share'); // staff

        $this->assertSame(601, $order->fresh()?->office_share); // 600.5

        $log = ActivityLog::query()->where('event', ActivityEvent::Updated)->sole();
        $this->assertEquals(['fee' => 5000, 'office_share' => 500, 'fee_modified' => false], $log->before);
        $this->assertEquals(['fee' => 6005, 'office_share' => 601, 'fee_modified' => true], $log->after);
    }

    #[Test]
    public function a_share_set_by_hand_or_fixed_stays_when_the_fee_changes(): void
    {
        $byHand = Order::factory()->create(['fee' => 5000, 'office_share' => 700, 'share_percent' => 10, 'share_modified' => true]);
        $fixed = Order::factory()->create(['fee' => 5000, 'office_share' => 300, 'share_percent' => null]);

        foreach ([$byHand, $fixed] as $order) {
            $this->actingAsClerkUser($this->admin)
                ->patchJson("/api/v1/orders/{$order->id}", ['updated_at' => '2026-12-02T14:30:00+03:00', 'fee' => 8000])
                ->assertOk()
                ->assertJsonPath('data.fee', 8000);
        }

        $this->assertSame(700, $byHand->fresh()?->office_share);
        $this->assertSame(300, $fixed->fresh()?->office_share);
    }

    #[Test]
    public function the_admin_edits_the_office_share_of_one_order(): void
    {
        $order = Order::factory()->delivered()->create(['fee' => 150, 'office_share' => 50]);

        $this->actingAsClerkUser($this->admin)
            ->patchJson("/api/v1/orders/{$order->id}/office-share", ['office_share' => 70, 'updated_at' => '2026-12-02T14:30:00+03:00'])
            ->assertOk()
            ->assertJsonPath('data.office_share', 70)
            ->assertJsonPath('data.share_modified', true)
            ->assertJsonPath('data.fee_modified', false);

        $log = ActivityLog::query()->where('event', ActivityEvent::ShareUpdated)->sole();
        $this->assertSame(['office_share' => 50, 'share_modified' => false], $log->before);
        $this->assertSame(['office_share' => 70, 'share_modified' => true], $log->after);
    }

    #[Test]
    public function staff_cannot_edit_the_office_share(): void
    {
        $order = Order::factory()->create(['office_share' => 50]);

        $this->actingAsClerkUser($this->staff)
            ->patchJson("/api/v1/orders/{$order->id}/office-share", ['office_share' => 0, 'updated_at' => '2026-12-02T14:30:00+03:00'])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->assertSame(50, $order->fresh()?->office_share);
    }

    #[Test]
    public function the_office_share_stays_between_zero_and_the_fee(): void
    {
        $order = Order::factory()->create(['fee' => 150]);

        $this->actingAsClerkUser($this->admin)
            ->patchJson("/api/v1/orders/{$order->id}/office-share", ['office_share' => 151, 'updated_at' => '2026-12-02T14:30:00+03:00'])
            ->assertConflict()
            ->assertJsonPath('code', 'SHARE_GREATER_THAN_FEE')
            ->assertJsonPath('message', 'حصة المكتب أكبر من الأجرة.');

        $this->actingAsClerkUser($this->admin)
            ->patchJson("/api/v1/orders/{$order->id}/office-share", ['office_share' => -1, 'updated_at' => '2026-12-02T14:30:00+03:00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['office_share']);
    }

    #[Test]
    public function the_office_share_of_a_cancelled_order_is_not_edited(): void
    {
        $order = Order::factory()->cancelled()->create();

        $this->actingAsClerkUser($this->admin)
            ->patchJson("/api/v1/orders/{$order->id}/office-share", ['office_share' => 10, 'updated_at' => '2026-12-02T14:30:00+03:00'])
            ->assertConflict()
            ->assertJsonPath('code', 'ORDER_FINAL');
    }

    #[Test]
    public function the_fee_and_share_of_an_order_counted_in_a_payment_are_fixed(): void
    {
        $captain = Captain::factory()->create();
        $paymentId = DB::table('captain_payments')->insertGetId([
            'captain_id' => $captain->id, 'amount' => 50, 'received_by' => $this->admin->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $order = Order::factory()->delivered($captain)->create(['office_share' => 50, 'locked_by_payment_id' => $paymentId]);

        $this->actingAsClerkUser($this->admin)
            ->patchJson("/api/v1/orders/{$order->id}/office-share", ['office_share' => 10, 'updated_at' => '2026-12-02T14:30:00+03:00'])
            ->assertConflict()
            ->assertJsonPath('code', 'ORDER_LOCKED')
            ->assertJsonPath('context.payment_id', $paymentId);

        $this->assertSame(50, $order->fresh()?->office_share);
    }
}
