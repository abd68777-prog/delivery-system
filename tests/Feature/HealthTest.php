<?php

namespace Tests\Feature;

use App\Jobs\QueueHeartbeat;
use App\Services\SystemHealth;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class HealthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-02 09:00:00');
        $this->heartbeat('default');
        $this->heartbeat('realtime');
    }

    #[Test]
    public function health_is_public_and_checks_the_database_cache_and_queue(): void
    {
        $this->diskIs(['used_percent' => 72.4, 'free_gb' => 27.6, 'total_gb' => 100.0]);

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'data' => [
                    'status' => 'ok',
                    'server_time' => '2026-12-02T09:00:00+03:00',
                    'checks' => [
                        'database' => 'ok',
                        'cache' => 'ok',
                        'queue' => 'ok',
                        'disk' => ['used_percent' => 72.4, 'free_gb' => 27.6, 'total_gb' => 100],
                    ],
                ],
            ]);
    }

    #[Test]
    public function the_disk_usage_is_read_from_the_server(): void
    {
        $disk = $this->getJson('/api/v1/health')->assertOk()->json('data.checks.disk');

        $this->assertSame(['used_percent', 'free_gb', 'total_gb'], array_keys($disk));
        $this->assertGreaterThan(0, $disk['total_gb']);
        $this->assertLessThanOrEqual($disk['total_gb'], $disk['free_gb']);
        $this->assertEqualsWithDelta(100 - $disk['free_gb'] / $disk['total_gb'] * 100, $disk['used_percent'], 1);
    }

    #[Test]
    public function a_nearly_full_disk_is_still_ok(): void
    {
        $this->diskIs(['used_percent' => 99.9, 'free_gb' => 0.1, 'total_gb' => 100.0]);

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.checks.disk.used_percent', 99.9);
    }

    #[Test]
    public function a_disk_that_cannot_be_read_is_left_out(): void
    {
        $this->app->useStoragePath('/no/such/folder');

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('data.checks', ['database' => 'ok', 'cache' => 'ok', 'queue' => 'ok']);
    }

    #[Test]
    public function a_service_that_does_not_answer_is_named_without_its_reason(): void
    {
        $this->partialMock(SystemHealth::class, function (MockInterface $mock) {
            $mock->shouldReceive('database')->andThrow(new RuntimeException('SQLSTATE[HY000] [2002] mysql:3306 refused'));
        });

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'message' => 'الخادم يعمل لكن هذه الخدمات لا تستجيب: قاعدة البيانات. أبلغ مسؤول السيرفر.',
                'code' => 'SERVICE_UNAVAILABLE',
                'context' => ['checks' => ['database' => 'failed', 'cache' => 'ok', 'queue' => 'ok']],
            ]);
    }

    #[Test]
    public function a_cache_that_is_down_is_reported_although_the_rate_limit_counts_in_it(): void
    {
        $this->mock(RateLimiter::class, function (MockInterface $mock) {
            $mock->shouldReceive('limiter')->andThrow(new RuntimeException('redis: Name does not resolve'));
        });
        $this->partialMock(SystemHealth::class, function (MockInterface $mock) {
            $mock->shouldReceive('cache')->andThrow(new RuntimeException('redis: Name does not resolve'));
        });

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('code', 'SERVICE_UNAVAILABLE')
            ->assertJsonPath('context.checks.cache', 'failed');
    }

    #[Test]
    public function every_failed_service_is_named(): void
    {
        $this->partialMock(SystemHealth::class, function (MockInterface $mock) {
            $mock->shouldReceive('cache')->andThrow(new RuntimeException('redis down'));
            $mock->shouldReceive('queue')->andThrow(new RuntimeException('redis down'));
        });

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('message', 'الخادم يعمل لكن هذه الخدمات لا تستجيب: الكاش، طابور المهام. أبلغ مسؤول السيرفر.')
            ->assertJsonPath('context.checks', ['database' => 'ok', 'cache' => 'failed', 'queue' => 'failed']);
    }

    #[Test]
    public function a_heartbeat_up_to_five_minutes_old_is_ok(): void
    {
        $this->travel(5)->minutes();

        $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('data.checks.queue', 'ok');
    }

    #[Test]
    #[TestWith(['default'])]
    #[TestWith(['realtime'])]
    public function a_queue_without_a_heartbeat_fails(string $queue): void
    {
        Cache::forget(QueueHeartbeat::cacheKey($queue));

        $this->assertOnlyTheQueueFails($queue);
    }

    #[Test]
    #[TestWith(['default', 'realtime'])]
    #[TestWith(['realtime', 'default'])]
    public function a_heartbeat_older_than_five_minutes_fails_although_the_other_queue_is_fresh(string $dead, string $alive): void
    {
        $this->travel(301)->seconds();
        $this->heartbeat($alive);

        $this->assertOnlyTheQueueFails($dead);
    }

    /** The queue's name goes to the log, never to the public answer. */
    private function assertOnlyTheQueueFails(string $queue): void
    {
        Log::shouldReceive('warning')->once()->withArgs(
            fn (string $message, array $context) => str_contains($context['exception'], "No recent heartbeat on: {$queue}."),
        );

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertExactJson([
                'message' => 'الخادم يعمل لكن هذه الخدمات لا تستجيب: طابور المهام. أبلغ مسؤول السيرفر.',
                'code' => 'SERVICE_UNAVAILABLE',
                'context' => ['checks' => ['database' => 'ok', 'cache' => 'ok', 'queue' => 'failed']],
            ]);
    }

    private function heartbeat(string $queue): void
    {
        (new QueueHeartbeat($queue))->handle();
    }

    /**
     * @param  array{used_percent: float, free_gb: float, total_gb: float}  $usage
     */
    private function diskIs(array $usage): void
    {
        $this->partialMock(SystemHealth::class, function (MockInterface $mock) use ($usage) {
            $mock->shouldReceive('disk')->andReturn($usage);
        });
    }
}
