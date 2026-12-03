<?php

namespace Tests\Feature;

use App\Models\Captain;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * The orders table, the order detail and the quick search (SRS §5.1 04-05, §5.2).
 */
class OrderReadTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $admin;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class);
        $this->admin = User::factory()->admin()->linked()->create();
        $this->staff = User::factory()->linked()->create();
        Carbon::setTestNow('2026-12-03 12:00:00');
    }

    #[Test]
    public function the_list_is_newest_first_and_paginated(): void
    {
        $orders = Order::factory()->count(3)->create();

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/orders?per_page=2')
            ->assertOk()
            ->assertJsonPath('data.*.id', [$orders[2]->id, $orders[1]->id])
            ->assertJsonPath('meta', ['current_page' => 1, 'per_page' => 2, 'total' => 3, 'last_page' => 2]);
    }

    #[Test]
    public function the_list_filters_by_status_captain_customer_and_number(): void
    {
        $captain = Captain::factory()->create();
        $customer = Customer::factory()->create();
        $waiting = Order::factory()->create(['number' => 501]);
        $with = Order::factory()->withCaptain($captain)->create(['customer_id' => $customer->id]);
        $delivered = Order::factory()->delivered()->create();
        Order::factory()->cancelled()->create();

        $ids = fn (string $query) => $this->actingAsClerkUser($this->staff)->getJson('/api/v1/orders?'.$query)->assertOk()->json('data.*.id');

        $this->assertSame([$delivered->id, $with->id], $ids('status[]=CAPTAIN_WITH&status[]=DELIVERED'));
        $this->assertSame([$waiting->id], $ids('status=NEW'));
        $this->assertSame([$with->id], $ids('captain_id='.$captain->id));
        $this->assertSame([$with->id], $ids('customer_id='.$customer->id));
        $this->assertSame([$waiting->id], $ids('number=501'));
    }

    #[Test]
    public function the_list_filters_modified_fee_or_share(): void
    {
        $fee = Order::factory()->create(['fee_modified' => true]);
        $share = Order::factory()->create(['share_modified' => true]);
        Order::factory()->create();

        $ids = fn (string $modified) => $this->actingAsClerkUser($this->staff)->getJson('/api/v1/orders?modified='.$modified)->json('data.*.id');

        $this->assertSame([$fee->id], $ids('fee'));
        $this->assertSame([$share->id], $ids('share'));
        $this->assertSame([$share->id, $fee->id], $ids('any'));
    }

    #[Test]
    public function from_and_to_are_work_days_starting_at_six(): void
    {
        $lateNight = Order::factory()->create(['created_at' => '2026-12-03 02:00:00']); // work day 12-02
        $morning = Order::factory()->create(['created_at' => '2026-12-03 06:00:00']);   // work day 12-03
        $nextDay = Order::factory()->create(['created_at' => '2026-12-04 07:00:00']);   // work day 12-04

        $ids = fn (string $query) => $this->actingAsClerkUser($this->staff)->getJson('/api/v1/orders?'.$query)->json('data.*.id');

        $this->assertSame([$lateNight->id], $ids('from=2026-12-02&to=2026-12-02'));
        $this->assertSame([$morning->id], $ids('from=2026-12-03&to=2026-12-03'));
        $this->assertSame([$nextDay->id, $morning->id], $ids('from=2026-12-03'));
    }

    #[Test]
    public function invalid_filters_are_refused_in_arabic(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/orders?status[]=DONE&modified=price&from=2026-12-03&to=2026-12-01&per_page=500')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status.0', 'modified', 'to', 'per_page']);
    }

    #[Test]
    public function the_list_runs_the_same_number_of_queries_for_2_or_25_orders(): void
    {
        Order::factory()->withCaptain()->count(2)->create();
        app(SettingsService::class)->all(); // settings in the cache, as on a running server

        $few = $this->countQueries(fn () => $this->actingAsClerkUser($this->staff)->getJson('/api/v1/orders')->assertOk());

        Order::factory()->withCaptain()->count(23)->create(); // 25 orders, 25 captains
        $many = $this->countQueries(fn () => $this->actingAsClerkUser($this->staff)->getJson('/api/v1/orders')->assertOk()->assertJsonCount(25, 'data'));

        $this->assertSame($few, $many);
    }

    #[Test]
    public function the_detail_has_everything_and_the_office_share_only_for_the_admin(): void
    {
        $order = Order::factory()->withCaptain()->create(['office_share' => 30, 'notes' => 'الباب الخلفي']);

        $this->actingAsClerkUser($this->admin)
            ->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $order->id)
            ->assertJsonPath('data.notes', 'الباب الخلفي')
            ->assertJsonPath('data.office_share', 30)
            ->assertJsonPath('data.prints', [])
            ->assertJsonStructure(['data' => ['body', 'address_id', 'is_locked', 'status_history', 'actions', 'updated_at', 'alerts']]);

        $this->actingAsClerkUser($this->staff)
            ->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.office_share');

        $this->actingAsClerkUser($this->staff)->getJson('/api/v1/orders/999999')->assertNotFound();
    }

    #[Test]
    public function the_detail_runs_the_same_number_of_queries_however_long_its_history(): void
    {
        $short = Order::factory()->create();
        $long = Order::factory()->create();
        $captains = Captain::factory()->count(3)->create();

        $this->actingAsClerkUser($this->staff)->postJson("/api/v1/orders/{$long->id}/assign", ['captain_id' => $captains[0]->id])->assertOk();
        $this->actingAsClerkUser($this->staff)->postJson("/api/v1/orders/{$long->id}/reassign", ['captain_id' => $captains[1]->id])->assertOk();
        $this->actingAsClerkUser($this->staff)->postJson("/api/v1/orders/{$long->id}/reassign", ['captain_id' => $captains[2]->id])->assertOk();
        $this->actingAsClerkUser($this->staff)->postJson("/api/v1/orders/{$long->id}/unassign")->assertOk();

        $few = $this->countQueries(fn () => $this->actingAsClerkUser($this->staff)->getJson("/api/v1/orders/{$short->id}")->assertOk());
        $many = $this->countQueries(fn () => $this->actingAsClerkUser($this->staff)->getJson("/api/v1/orders/{$long->id}")
            ->assertOk()->assertJsonCount(4, 'data.status_history'));

        $this->assertSame($few, $many);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function actionsMatrix(): array
    {
        return [
            'NEW admin' => ['new', 'admin', ['assign', 'edit', 'edit_fee', 'edit_share', 'cancel']],
            'NEW staff' => ['new', 'staff', ['assign', 'edit', 'edit_fee']],
            'CAPTAIN_WITH admin' => ['with', 'admin', ['reassign', 'unassign', 'deliver', 'edit', 'edit_fee', 'edit_share', 'print', 'download_pdf', 'whatsapp_captain', 'cancel']],
            'CAPTAIN_WITH staff' => ['with', 'staff', ['reassign', 'unassign', 'deliver', 'edit', 'edit_fee', 'print', 'download_pdf', 'whatsapp_captain']],
            'DELIVERED admin' => ['delivered', 'admin', ['edit_share', 'reopen']],
            'DELIVERED staff' => ['delivered', 'staff', []],
            'DELIVERED locked admin' => ['locked', 'admin', []],
            'DELIVERED locked staff' => ['locked', 'staff', []],
            'CANCELLED admin' => ['cancelled', 'admin', []],
            'CANCELLED staff' => ['cancelled', 'staff', []],
        ];
    }

    /**
     * @param  list<string>  $allowed
     */
    #[Test]
    #[DataProvider('actionsMatrix')]
    public function actions_follow_the_status_and_the_role(string $state, string $role, array $allowed): void
    {
        $order = match ($state) {
            'new' => Order::factory()->create(),
            'with' => Order::factory()->withCaptain()->create(),
            'delivered' => Order::factory()->delivered()->create(),
            'locked' => $this->lockedOrder(),
            default => Order::factory()->cancelled()->create(),
        };

        $all = ['assign', 'reassign', 'unassign', 'deliver', 'edit', 'edit_fee', 'edit_share', 'print', 'download_pdf', 'whatsapp_captain', 'cancel', 'reopen'];
        $expected = array_combine($all, array_map(fn (string $action) => in_array($action, $allowed, true), $all));

        $this->actingAsClerkUser($role === 'admin' ? $this->admin : $this->staff)
            ->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.actions', $expected);
    }

    #[Test]
    public function quick_search_finds_an_order_by_its_number(): void
    {
        $order = Order::factory()->create(['number' => 1024]);
        Order::factory()->create(['number' => 10240]);

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/search?q=1024')
            ->assertOk()
            ->assertJsonPath('data.orders.*.id', [$order->id])
            ->assertJsonPath('data.customers', []);

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/search?q='.urlencode('١٠٢٤'))
            ->assertJsonPath('data.orders.*.id', [$order->id]);
    }

    #[Test]
    public function quick_search_finds_a_customer_and_his_latest_orders_by_mobile_in_any_form(): void
    {
        $customer = Customer::factory()->create(['mobile' => '0944123456', 'name' => 'أبو أحمد']);
        $orders = Order::factory()->count(12)->create(['customer_id' => $customer->id]);
        Order::factory()->create(); // another customer

        foreach (['0944123456', '+963 944 123 456', '00963944123456', '٠٩٤٤١٢٣٤٥٦'] as $q) {
            $this->actingAsClerkUser($this->staff)
                ->getJson('/api/v1/search?q='.urlencode($q))
                ->assertOk()
                ->assertJsonPath('data.customers.0.name', 'أبو أحمد')
                ->assertJsonPath('data.customers.0.orders_count', 12)
                ->assertJsonCount(10, 'data.orders')
                ->assertJsonPath('data.orders.0.id', $orders[11]->id);
        }
    }

    #[Test]
    public function quick_search_without_a_match_returns_empty_lists(): void
    {
        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/search?q=0999999999')
            ->assertOk()
            ->assertExactJson(['data' => ['orders' => [], 'customers' => []]]);

        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/search?q=')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['q']);
    }

    #[Test]
    public function quick_search_is_rate_limited_per_user(): void
    {
        config(['app.search_rate_limit' => 2]);

        $this->actingAsClerkUser($this->staff)->getJson('/api/v1/search?q=1')->assertOk();
        $this->actingAsClerkUser($this->staff)->getJson('/api/v1/search?q=2')->assertOk();
        $this->actingAsClerkUser($this->staff)
            ->getJson('/api/v1/search?q=3')
            ->assertTooManyRequests()
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertJsonPath('message', 'طلبات كثيرة خلال وقت قصير، انتظر قليلًا ثم حاول مجددًا.')
            ->assertHeader('Retry-After');

        // Another user (another device in the same office) is not affected.
        $this->actingAsClerkUser($this->admin)->getJson('/api/v1/search?q=1')->assertOk();
    }

    #[Test]
    public function settings_are_read_from_the_cache_store_once_per_request(): void
    {
        $settings = app(SettingsService::class);
        $seen = [];
        $seen[] = $settings->waitingAlertMinutes(); // store miss: loaded from the database
        $seen[] = $settings->waitingAlertMinutes(); // read from the store, memoized from now on

        // Changed behind the service's back (row and store): the same request
        // keeps the memoized value instead of reading the store for every row.
        Setting::query()->where('key', 'waiting_alert_minutes')->update(['value' => json_encode(15)]);
        Cache::forget('settings');
        $seen[] = $settings->waitingAlertMinutes();

        // flush() (called after every settings change) clears the memo too.
        $settings->flush();
        $seen[] = $settings->waitingAlertMinutes();

        $this->assertSame([10, 10, 10, 15], $seen);
    }

    private function lockedOrder(): Order
    {
        $captain = Captain::factory()->create();
        $paymentId = DB::table('captain_payments')->insertGetId([
            'captain_id' => $captain->id, 'amount' => 0, 'received_by' => $this->admin->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return Order::factory()->delivered($captain)->create(['locked_by_payment_id' => $paymentId]);
    }

    private function countQueries(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
