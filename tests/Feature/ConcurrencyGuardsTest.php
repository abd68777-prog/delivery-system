<?php

namespace Tests\Feature;

use App\Enums\ErrorCode;
use App\Exceptions\ApiException;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Idempotency;
use App\Services\OrderGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * client_uuid (idempotent creation) and STALE_ORDER (optimistic concurrency),
 * used by the order and payment endpoints.
 */
class ConcurrencyGuardsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_same_client_uuid_creates_once_and_returns_the_same_record(): void
    {
        $uuid = (string) Str::uuid();
        $calls = 0;
        $create = function () use ($uuid, &$calls) {
            $calls++;

            return Order::factory()->create(['client_uuid' => $uuid]);
        };

        [$first, $created] = app(Idempotency::class)->once(Order::class, $uuid, $create);
        [$again, $createdAgain] = app(Idempotency::class)->once(Order::class, $uuid, $create);

        $this->assertTrue($created);
        $this->assertFalse($createdAgain);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, $calls);
        $this->assertSame(1, Order::query()->where('client_uuid', $uuid)->count());
    }

    #[Test]
    public function a_different_client_uuid_creates_another_record(): void
    {
        $idempotency = app(Idempotency::class);

        foreach ([(string) Str::uuid(), (string) Str::uuid()] as $uuid) {
            $idempotency->once(Order::class, $uuid, fn () => Order::factory()->create(['client_uuid' => $uuid]));
        }

        $this->assertSame(2, Order::query()->count());
    }

    #[Test]
    public function a_duplicate_arriving_at_the_same_moment_gets_the_first_record(): void
    {
        $uuid = (string) Str::uuid();
        $first = null;

        // The other request commits between this one's check and its insert,
        // so the insert itself hits the unique index.
        [$order, $created] = app(Idempotency::class)->once(
            Order::class,
            $uuid,
            function () use ($uuid, &$first) {
                $first = Order::factory()->create(['client_uuid' => $uuid]);

                return Order::factory()->create(['client_uuid' => $uuid]);
            },
        );

        $this->assertFalse($created);
        $this->assertSame($first?->id, $order->id);
        $this->assertSame(1, Order::query()->where('client_uuid', $uuid)->count());
    }

    #[Test]
    public function an_order_edited_with_the_last_seen_updated_at_passes(): void
    {
        $order = Order::factory()->create();

        app(OrderGuard::class)->ensureFresh($order, $order->updated_at?->toIso8601String() ?? '');

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function an_order_changed_since_is_stale_with_who_changed_it(): void
    {
        Carbon::setTestNow('2026-12-02 14:30:00');
        $order = Order::factory()->create();
        $seen = $order->updated_at?->toIso8601String() ?? '';

        // Another device edits it a minute later.
        Carbon::setTestNow('2026-12-02 14:31:00');
        $other = User::factory()->create(['name' => 'سامر']);
        $this->actingAs($other);
        DB::transaction(function () use ($order) {
            $order->forceFill(['body' => 'نص جديد'])->save();
            app(ActivityLogger::class)->logChanges($order);
        });

        try {
            app(OrderGuard::class)->ensureFresh($order->fresh() ?? $order, $seen);
            $this->fail('A stale edit should be refused');
        } catch (ApiException $e) {
            $this->assertSame(ErrorCode::StaleOrder, $e->errorCode);
            $this->assertSame(409, $e->errorCode->status());
            $this->assertSame('عُدّل الطلب من جهاز آخر، حدّث الصفحة ثم أعد المحاولة.', $e->getMessage());
            $this->assertSame('2026-12-02T14:31:00+03:00', $e->context['current_updated_at']);
            $this->assertSame(['id' => $other->id, 'name' => 'سامر'], $e->context['updated_by']);
        }

        $this->assertSame(1, ActivityLog::query()->count());
    }

    #[Test]
    public function a_missing_or_malformed_updated_at_is_stale(): void
    {
        $order = Order::factory()->create();

        foreach (['', 'not a date'] as $value) {
            try {
                app(OrderGuard::class)->ensureFresh($order, $value);
                $this->fail("'{$value}' should be refused");
            } catch (ApiException $e) {
                $this->assertSame(ErrorCode::StaleOrder, $e->errorCode);
            }
        }
    }
}
