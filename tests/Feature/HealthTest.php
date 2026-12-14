<?php

namespace Tests\Feature;

use App\Services\SystemHealth;
use Illuminate\Cache\RateLimiter;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class HealthTest extends TestCase
{
    #[Test]
    public function health_is_public_and_checks_the_database_cache_and_queue(): void
    {
        $this->travelTo('2026-12-02 09:00:00');

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertExactJson([
                'data' => [
                    'status' => 'ok',
                    'server_time' => '2026-12-02T09:00:00+03:00',
                    'checks' => ['database' => 'ok', 'cache' => 'ok', 'queue' => 'ok'],
                ],
            ]);
    }

    #[Test]
    public function a_service_that_does_not_answer_is_named_without_its_reason(): void
    {
        $this->partialMock(SystemHealth::class, function (MockInterface $mock) {
            $mock->shouldReceive('database')->andThrow(new RuntimeException('SQLSTATE[HY000] [2002] mysql:3306 refused'));
        });

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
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
            $mock->shouldReceive('attempts')->andThrow(new RuntimeException('redis: Name does not resolve'));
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
}
