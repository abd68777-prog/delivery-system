<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Models\ActivityLog;
use App\Models\Captain;
use App\Models\CaptainPayment;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * Recording a payment and the lock rule (SRS §4.5).
 */
class PaymentTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $admin;

    private Captain $captain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class);
        $this->admin = User::factory()->admin()->linked()->create(['name' => 'المدير']);

        // The SRS example: 21 × 50 + 2 × 70 = 1,190.
        $this->captain = Captain::factory()->create();
        Order::factory()->count(21)->delivered($this->captain)->create(['office_share' => 50]);
        Order::factory()->count(2)->delivered($this->captain)->create(['office_share' => 70]);
    }

    #[Test]
    public function a_partial_payment_leaves_the_rest_and_locks_the_delivered_orders(): void
    {
        Carbon::setTestNow('2026-12-02 18:00:00');

        $this->pay(700, note: 'دفعة المساء')
            ->assertCreated()
            ->assertJsonPath('data.total_due', 1190)
            ->assertJsonPath('data.total_paid', 700)
            ->assertJsonPath('data.balance', 490)
            ->assertJsonPath('data.suggested_payment', 490)
            ->assertJsonPath('data.payments.0.amount', 700)
            ->assertJsonPath('data.payments.0.note', 'دفعة المساء')
            ->assertJsonPath('data.payments.0.received_by', ['id' => $this->admin->id, 'name' => 'المدير'])
            ->assertJsonPath('data.payments.0.paid_at', '2026-12-02T18:00:00+03:00')
            ->assertJsonPath('data.payments.0.locked_orders_count', 23);

        $payment = CaptainPayment::query()->sole();
        $this->assertSame(23, Order::query()->where('locked_by_payment_id', $payment->id)->count());
    }

    #[Test]
    public function a_full_payment_brings_the_balance_to_zero(): void
    {
        $this->pay(700)->assertCreated();

        $this->pay(490)
            ->assertCreated()
            ->assertJsonPath('data.balance', 0)
            ->assertJsonPath('data.suggested_payment', 0)
            ->assertJsonPath('data.payments.*.amount', [490, 700]);
    }

    #[Test]
    public function more_than_the_balance_is_refused_and_nothing_is_saved(): void
    {
        $uuid = (string) Str::uuid();

        $this->pay(1191, uuid: $uuid)
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_EXCEEDS_BALANCE')
            ->assertJsonPath('message', 'المبلغ أكبر من الرصيد المتبقي (1190 ل.س).')
            ->assertJsonPath('context.balance', 1190);

        $this->assertSame(0, CaptainPayment::query()->count());
        $this->assertSame(0, Order::query()->whereNotNull('locked_by_payment_id')->count());

        // The refused uuid is still free for the corrected retry.
        $this->pay(1190, uuid: $uuid)->assertCreated()->assertJsonPath('data.balance', 0);
    }

    #[Test]
    public function nothing_can_be_paid_without_a_balance(): void
    {
        $this->pay(1190)->assertCreated();

        $this->pay(1)
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_EXCEEDS_BALANCE')
            ->assertJsonPath('context.balance', 0);
    }

    #[Test]
    public function a_retry_with_the_same_client_uuid_does_not_deduct_twice(): void
    {
        $uuid = (string) Str::uuid();

        $this->pay(700, uuid: $uuid)->assertCreated()->assertJsonPath('data.balance', 490);
        $this->pay(700, uuid: $uuid)->assertOk()->assertJsonPath('data.balance', 490);
        $this->pay(300, uuid: strtoupper($uuid))->assertOk()->assertJsonPath('data.balance', 490);

        $this->assertSame(1, CaptainPayment::query()->count());
        $this->assertSame(1, ActivityLog::query()->where('event', ActivityEvent::PaymentCreated)->count());
    }

    #[Test]
    public function only_orders_delivered_before_the_payment_are_locked(): void
    {
        $withCaptain = Order::factory()->withCaptain($this->captain)->create(['office_share' => 40]);
        $cancelled = Order::factory()->withCaptain($this->captain)->cancelled()->create(['office_share' => 40]);
        $otherCaptain = Order::factory()->delivered()->create(['office_share' => 40]);

        $this->pay(100)->assertCreated();
        $first = CaptainPayment::query()->sole();

        $later = Order::factory()->delivered($this->captain)->create(['office_share' => 60]);
        $this->pay(100)->assertCreated()->assertJsonPath('data.payments.0.locked_orders_count', 1);

        $this->assertNull($withCaptain->refresh()->locked_by_payment_id);
        $this->assertNull($cancelled->refresh()->locked_by_payment_id);
        $this->assertNull($otherCaptain->refresh()->locked_by_payment_id);
        $this->assertNotSame($first->id, $later->refresh()->locked_by_payment_id);
        $this->assertSame(23, Order::query()->where('locked_by_payment_id', $first->id)->count());
    }

    #[Test]
    public function a_locked_order_refuses_fee_share_and_reopen(): void
    {
        Carbon::setTestNow('2026-12-02 18:00:00');
        $order = Order::query()->where('captain_id', $this->captain->id)->firstOrFail();
        $this->pay(100)->assertCreated();
        $order->refresh();
        $updatedAt = $order->updated_at?->toIso8601String();

        $this->actingAsClerkUser($this->admin)
            ->patchJson("/api/v1/orders/{$order->id}/office-share", ['office_share' => 10, 'updated_at' => $updatedAt])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ORDER_LOCKED');

        $this->actingAsClerkUser($this->admin)
            ->postJson("/api/v1/orders/{$order->id}/reopen")
            ->assertStatus(409)
            ->assertJsonPath('code', 'ORDER_LOCKED');

        $this->actingAsClerkUser($this->admin)
            ->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.is_locked', true)
            ->assertJsonPath('data.actions.edit_fee', false)
            ->assertJsonPath('data.actions.edit_share', false)
            ->assertJsonPath('data.actions.reopen', false);

        $this->assertSame(50, $order->refresh()->office_share);
        $this->assertSame('DELIVERED', $order->status->value);
    }

    #[Test]
    public function a_locked_order_refuses_a_fee_change(): void
    {
        // Only delivered orders are locked, and a delivered order's fee is
        // never edited (ORDER_FINAL); the lock also stops it being reopened
        // to edit it, so the counted fee cannot change.
        $order = Order::query()->where('captain_id', $this->captain->id)->firstOrFail();
        $this->pay(100)->assertCreated();

        $this->actingAsClerkUser($this->admin)
            ->patchJson("/api/v1/orders/{$order->id}", ['fee' => 999, 'updated_at' => $order->refresh()->updated_at?->toIso8601String()])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ORDER_FINAL');

        $this->assertNotSame(999, $order->refresh()->fee);
    }

    #[Test]
    public function the_payment_is_logged_with_who_received_it(): void
    {
        $this->pay(700)->assertCreated();

        $log = ActivityLog::query()->where('event', ActivityEvent::PaymentCreated)->sole();
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertSame(700, $log->after['amount'] ?? null);
        $this->assertSame(1190, $log->after['balance_before'] ?? null);
        $this->assertSame(23, $log->after['locked_orders_count'] ?? null);
    }

    #[Test]
    public function a_deactivated_captain_can_still_pay_what_they_owe(): void
    {
        $this->captain->update(['is_active' => false]);

        $this->pay(1190)->assertCreated()->assertJsonPath('data.balance', 0);
    }

    #[Test]
    public function staff_are_refused(): void
    {
        $staff = User::factory()->linked()->create();

        $this->actingAsClerkUser($staff)
            ->postJson("/api/v1/accounting/captains/{$this->captain->id}/payments", ['client_uuid' => (string) Str::uuid(), 'amount' => 100])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->assertSame(0, CaptainPayment::query()->count());
    }

    #[Test]
    public function invalid_input_is_refused_in_arabic(): void
    {
        $url = "/api/v1/accounting/captains/{$this->captain->id}/payments";

        foreach ([0, 10.5, '12.5', -5, 'abc', null] as $amount) {
            $this->actingAsClerkUser($this->admin)
                ->postJson($url, ['client_uuid' => (string) Str::uuid(), 'amount' => $amount])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['amount']);
        }

        $this->actingAsClerkUser($this->admin)
            ->postJson($url, ['amount' => 100])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['client_uuid'])
            ->assertJsonPath('errors.client_uuid.0', 'حقل معرّف النموذج مطلوب.');

        $this->actingAsClerkUser($this->admin)
            ->postJson('/api/v1/accounting/captains/999/payments', ['client_uuid' => (string) Str::uuid(), 'amount' => 100])
            ->assertNotFound();
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    private function pay(int $amount, ?string $uuid = null, ?string $note = null): TestResponse
    {
        return $this->actingAsClerkUser($this->admin)->postJson("/api/v1/accounting/captains/{$this->captain->id}/payments", [
            'client_uuid' => $uuid ?? (string) Str::uuid(),
            'amount' => $amount,
            'note' => $note,
        ]);
    }
}
