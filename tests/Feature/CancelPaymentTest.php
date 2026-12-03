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
 * Cancelling the last payment (SRS §4.5).
 */
class CancelPaymentTest extends TestCase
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

        // The SRS example: 1,190 due.
        $this->captain = Captain::factory()->create();
        Order::factory()->count(21)->delivered($this->captain)->create(['office_share' => 50]);
        Order::factory()->count(2)->delivered($this->captain)->create(['office_share' => 70]);
    }

    #[Test]
    public function cancelling_brings_the_balance_back_and_opens_the_orders(): void
    {
        $payment = $this->pay(700);
        $this->assertSame(23, Order::query()->where('locked_by_payment_id', $payment->id)->count());

        Carbon::setTestNow('2026-12-02 20:00:00');
        $this->cancel($payment->id, '  سُجّل المبلغ خطأ  ')
            ->assertOk()
            ->assertJsonPath('data.balance', 1190)
            ->assertJsonPath('data.total_paid', 0)
            ->assertJsonPath('data.suggested_payment', 1190)
            ->assertJsonPath('data.payments.0.id', $payment->id)
            ->assertJsonPath('data.payments.0.is_cancelled', true)
            ->assertJsonPath('data.payments.0.cancel_reason', 'سُجّل المبلغ خطأ')
            ->assertJsonPath('data.payments.0.cancelled_by', ['id' => $this->admin->id, 'name' => 'المدير'])
            ->assertJsonPath('data.payments.0.cancelled_at', '2026-12-02T20:00:00+03:00')
            ->assertJsonPath('data.payments.0.locked_orders_count', 0);

        $this->assertSame(0, Order::query()->whereNotNull('locked_by_payment_id')->count());

        // Open again: the share can be edited and the order reopened.
        $order = Order::query()->where('captain_id', $this->captain->id)->firstOrFail();
        $this->actingAsClerkUser($this->admin)
            ->getJson("/api/v1/orders/{$order->id}")
            ->assertJsonPath('data.is_locked', false)
            ->assertJsonPath('data.actions.edit_share', true)
            ->assertJsonPath('data.actions.reopen', true);
    }

    #[Test]
    public function only_the_last_payment_can_be_cancelled(): void
    {
        $first = $this->pay(700);
        Order::factory()->count(4)->delivered($this->captain)->create(['office_share' => 50]);
        $second = $this->pay(200);

        $this->cancel($first->id)
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_NOT_LAST')
            ->assertJsonPath('message', 'يمكن إلغاء آخر دفعة فعّالة للكابتن فقط، حدّث الصفحة لترى آخر دفعة.')
            ->assertJsonPath('context.last_payment_id', $second->id);

        $this->assertFalse($first->refresh()->is_cancelled);
        $lockedByFirst = [Order::query()->where('locked_by_payment_id', $first->id)->count()];

        // The second only opens its own 4 orders; the first keeps its 23 locked.
        $this->cancel($second->id)->assertOk()->assertJsonPath('data.balance', 690);
        $lockedByFirst[] = Order::query()->where('locked_by_payment_id', $first->id)->count();
        $this->assertSame([23, 23], $lockedByFirst);
        $this->assertSame(23, Order::query()->whereNotNull('locked_by_payment_id')->count());

        // Now the first is the last one that is not cancelled.
        $this->cancel($first->id)->assertOk()->assertJsonPath('data.balance', 1390);
    }

    #[Test]
    public function a_double_click_does_not_cancel_a_second_payment(): void
    {
        $first = $this->pay(700);
        $second = $this->pay(100);

        $this->cancel($second->id)->assertOk();
        $this->cancel($second->id)
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_NOT_LAST')
            ->assertJsonPath('context.last_payment_id', $first->id);

        $this->assertFalse($first->refresh()->is_cancelled);
    }

    #[Test]
    public function without_an_active_payment_there_is_nothing_to_cancel(): void
    {
        $payment = $this->pay(1190);
        $this->cancel($payment->id)->assertOk();

        $this->cancel($payment->id)
            ->assertStatus(409)
            ->assertJsonPath('code', 'NO_PAYMENT_TO_CANCEL')
            ->assertJsonPath('message', 'لا توجد دفعة فعّالة لهذا الكابتن.');
    }

    #[Test]
    public function another_captains_payment_is_not_the_last_one(): void
    {
        $mine = $this->pay(100);
        $other = CaptainPayment::factory()->create();

        $this->cancel($other->id)
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_NOT_LAST')
            ->assertJsonPath('context.last_payment_id', $mine->id);

        $this->assertFalse($other->refresh()->is_cancelled);
    }

    #[Test]
    public function the_cancel_is_logged(): void
    {
        $payment = $this->pay(700);
        $this->cancel($payment->id, 'خطأ بالمبلغ')->assertOk();

        $log = ActivityLog::query()->where('event', ActivityEvent::PaymentCancelled)->sole();
        $this->assertSame($payment->id, $log->entity_id);
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertSame('خطأ بالمبلغ', $log->after['cancel_reason'] ?? null);
        $this->assertSame(23, $log->after['unlocked_orders_count'] ?? null);
    }

    #[Test]
    public function the_reason_and_the_payment_are_required(): void
    {
        $payment = $this->pay(700);
        $url = "/api/v1/accounting/captains/{$this->captain->id}/payments/cancel-last";

        $this->actingAsClerkUser($this->admin)
            ->postJson($url, ['payment_id' => $payment->id, 'reason' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason'])
            ->assertJsonPath('errors.reason.0', 'حقل السبب مطلوب.');

        $this->actingAsClerkUser($this->admin)
            ->postJson($url, ['reason' => 'خطأ'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payment_id']);

        $this->assertFalse($payment->refresh()->is_cancelled);
    }

    #[Test]
    public function staff_are_refused(): void
    {
        $payment = $this->pay(700);
        $staff = User::factory()->linked()->create();

        $this->actingAsClerkUser($staff)
            ->postJson("/api/v1/accounting/captains/{$this->captain->id}/payments/cancel-last", ['payment_id' => $payment->id, 'reason' => 'خطأ'])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->assertFalse($payment->refresh()->is_cancelled);
    }

    private function pay(int $amount): CaptainPayment
    {
        $this->actingAsClerkUser($this->admin)
            ->postJson("/api/v1/accounting/captains/{$this->captain->id}/payments", ['client_uuid' => (string) Str::uuid(), 'amount' => $amount])
            ->assertCreated();

        return CaptainPayment::query()->latest('id')->firstOrFail();
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    private function cancel(int $paymentId, string $reason = 'سُجّلت خطأ'): TestResponse
    {
        return $this->actingAsClerkUser($this->admin)->postJson(
            "/api/v1/accounting/captains/{$this->captain->id}/payments/cancel-last",
            ['payment_id' => $paymentId, 'reason' => $reason],
        );
    }
}
