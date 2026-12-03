<?php

namespace Tests\Feature;

use App\Enums\ActivityEvent;
use App\Models\ActivityLog;
use App\Models\Captain;
use App\Models\Customer;
use App\Models\InvoicePrint;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * The invoice, its print log and duplicates (SRS §2.6, §2.7, §2.9).
 */
class InvoiceTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class);
        $this->staff = User::factory()->linked()->create(['name' => 'سامر']);
    }

    #[Test]
    public function the_invoice_has_the_office_the_order_and_the_captain_whatsapp_link(): void
    {
        Carbon::setTestNow('2026-12-02 14:30:00');
        $this->setting('office_name', 'مكتب النور');
        $this->setting('office_phone', '0112223344');
        $captain = Captain::factory()->create(['name' => 'أحمد', 'mobile' => '0944123456']);
        $order = Order::factory()->withCaptain($captain)->create([
            'number' => 1024,
            'customer_name' => 'خالد',
            'customer_mobile' => '0933111222',
            'address_text' => 'المزة، جانب الجامع',
            'body' => 'خبز وحليب',
            'notes' => 'الطابق الثالث',
            'fee' => 150,
        ]);

        $this->actingAsClerkUser($this->staff)
            ->getJson("/api/v1/orders/{$order->id}/invoice")
            ->assertOk()
            ->assertExactJson(['data' => [
                'office' => ['name' => 'مكتب النور', 'phone' => '0112223344', 'logo_url' => null],
                'order_number' => 1024,
                'created_at' => '2026-12-02T14:30:00+03:00',
                'customer_name' => 'خالد',
                'customer_mobile' => '0933111222',
                'address_text' => 'المزة، جانب الجامع',
                'body' => 'خبز وحليب',
                'notes' => 'الطابق الثالث',
                'fee' => 150,
                'fee_old_currency' => null,
                'captain_name' => 'أحمد',
                'is_duplicate' => false,
                'whatsapp_url' => 'https://wa.me/963944123456?text='.rawurlencode('طلب #1024'),
            ]]);
    }

    #[Test]
    public function the_old_currency_line_is_sent_only_when_the_setting_is_on(): void
    {
        $order = Order::factory()->withCaptain()->create(['fee' => 150]);
        $this->setting('invoice_show_old_currency', true);

        $this->actingAsClerkUser($this->staff)
            ->getJson("/api/v1/orders/{$order->id}/invoice")
            ->assertJsonPath('data.fee', 150)
            ->assertJsonPath('data.fee_old_currency', 15000);
    }

    #[Test]
    public function the_first_print_is_the_original_and_every_later_print_or_pdf_is_a_duplicate(): void
    {
        $order = Order::factory()->withCaptain()->create();
        $api = $this->actingAsClerkUser($this->staff);

        $api->getJson("/api/v1/orders/{$order->id}/invoice")->assertJsonPath('data.is_duplicate', false);

        $api->postJson("/api/v1/orders/{$order->id}/prints", ['type' => 'print'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'print')
            ->assertJsonPath('data.is_duplicate', false)
            ->assertJsonPath('data.user', ['id' => $this->staff->id, 'name' => 'سامر']);

        $api->getJson("/api/v1/orders/{$order->id}/invoice")->assertJsonPath('data.is_duplicate', true);

        $api->postJson("/api/v1/orders/{$order->id}/prints", ['type' => 'pdf'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'pdf')
            ->assertJsonPath('data.is_duplicate', true);

        $api->postJson("/api/v1/orders/{$order->id}/prints", ['type' => 'print'])->assertJsonPath('data.is_duplicate', true);
    }

    #[Test]
    public function a_pdf_first_is_the_original(): void
    {
        $order = Order::factory()->withCaptain()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/prints", ['type' => 'pdf'])
            ->assertJsonPath('data.is_duplicate', false);
    }

    #[Test]
    public function editing_the_customer_later_does_not_change_the_invoice(): void
    {
        $customer = Customer::factory()->create(['name' => 'خالد']);
        $order = Order::factory()->withCaptain()->create([
            'customer_id' => $customer->id,
            'customer_name' => 'خالد',
            'address_text' => 'المزة، جانب الجامع',
        ]);

        $customer->update(['name' => 'خالد المعدّل']);
        $customer->addresses()->update(['text' => 'عنوان جديد']);

        $this->actingAsClerkUser($this->staff)
            ->getJson("/api/v1/orders/{$order->id}/invoice")
            ->assertJsonPath('data.customer_name', 'خالد')
            ->assertJsonPath('data.address_text', 'المزة، جانب الجامع');
    }

    #[Test]
    public function an_order_without_a_captain_has_no_invoice(): void
    {
        $order = Order::factory()->create();

        $this->actingAsClerkUser($this->staff)
            ->getJson("/api/v1/orders/{$order->id}/invoice")
            ->assertStatus(409)
            ->assertJsonPath('code', 'ORDER_HAS_NO_CAPTAIN')
            ->assertJsonPath('message', 'أسند كابتنًا للطلب قبل طباعة فاتورته.');

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/prints", ['type' => 'print'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ORDER_HAS_NO_CAPTAIN');

        $this->assertSame(0, InvoicePrint::query()->count());
    }

    #[Test]
    public function a_delivered_or_cancelled_order_is_not_printed(): void
    {
        $delivered = Order::factory()->delivered()->create();
        $cancelled = Order::factory()->withCaptain()->cancelled()->create();

        foreach ([$delivered, $cancelled] as $order) {
            $this->actingAsClerkUser($this->staff)
                ->postJson("/api/v1/orders/{$order->id}/prints", ['type' => 'print'])
                ->assertStatus(409)
                ->assertJsonPath('code', 'ORDER_FINAL')
                ->assertJsonPath('context.status', $order->status->value);

            $this->actingAsClerkUser($this->staff)
                ->getJson("/api/v1/orders/{$order->id}/invoice")
                ->assertStatus(409)
                ->assertJsonPath('code', 'ORDER_FINAL');
        }
    }

    #[Test]
    public function the_type_must_be_print_or_pdf(): void
    {
        $order = Order::factory()->withCaptain()->create();

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/prints", ['type' => 'fax'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type']);

        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/prints", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type']);
    }

    #[Test]
    public function an_unknown_order_is_404(): void
    {
        $this->actingAsClerkUser($this->staff)->getJson('/api/v1/orders/999/invoice')->assertNotFound();
        $this->actingAsClerkUser($this->staff)->postJson('/api/v1/orders/999/prints', ['type' => 'print'])->assertNotFound();
    }

    #[Test]
    public function a_print_is_logged_without_touching_the_order(): void
    {
        Carbon::setTestNow('2026-12-02 14:30:00');
        $order = Order::factory()->withCaptain()->create();

        Carbon::setTestNow('2026-12-02 14:35:00');
        $this->actingAsClerkUser($this->staff)
            ->postJson("/api/v1/orders/{$order->id}/prints", ['type' => 'print'])
            ->assertJsonPath('data.printed_at', '2026-12-02T14:35:00+03:00');

        $log = ActivityLog::query()->where('event', ActivityEvent::Printed)->sole();
        $this->assertSame($order->id, $log->entity_id);
        $this->assertSame($this->staff->id, $log->user_id);
        $this->assertSame('print', $log->after['type'] ?? null);
        $this->assertFalse($log->after['is_duplicate'] ?? null);

        $this->assertSame('2026-12-02 14:30:00', $order->refresh()->updated_at?->toDateTimeString());
    }

    #[Test]
    public function the_order_detail_lists_the_prints_in_order(): void
    {
        $order = Order::factory()->withCaptain()->create();
        $api = $this->actingAsClerkUser($this->staff);
        $api->postJson("/api/v1/orders/{$order->id}/prints", ['type' => 'print']);
        $api->postJson("/api/v1/orders/{$order->id}/prints", ['type' => 'pdf']);

        $api->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.prints.*.type', ['print', 'pdf'])
            ->assertJsonPath('data.prints.*.is_duplicate', [false, true])
            ->assertJsonPath('data.prints.0.user.name', 'سامر')
            ->assertJsonPath('data.status_history.*.event', []);
    }

    private function setting(string $key, mixed $value): void
    {
        Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        app(SettingsService::class)->flush();
    }
}
