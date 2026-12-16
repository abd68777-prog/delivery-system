<?php

namespace Tests\Feature;

use App\Jobs\QueueHeartbeat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class QueueHeartbeatTest extends TestCase
{
    #[Test]
    public function the_scheduler_sends_one_to_each_queue_every_minute(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-02 09:01:00');

        $this->artisan('schedule:run')->assertSuccessful();

        Queue::assertPushed(QueueHeartbeat::class, 2);
        Queue::assertPushedOn('default', QueueHeartbeat::class);
        Queue::assertPushedOn('realtime', QueueHeartbeat::class);
    }

    #[Test]
    public function it_leaves_the_time_it_ran_under_its_own_queue(): void
    {
        $this->travelTo('2026-12-02 09:00:00');

        (new QueueHeartbeat('realtime'))->handle();

        $this->assertSame(now()->getTimestamp(), Cache::get('queue:heartbeat:realtime'));
        $this->assertNull(Cache::get('queue:heartbeat:default'));
    }
}
