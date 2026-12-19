<?php

namespace Tests\Feature;

use App\Jobs\QueueHeartbeat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Sentry\CheckInStatus;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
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

    #[Test]
    public function only_the_default_queue_checks_in_with_the_sentry_monitor(): void
    {
        $transport = new class implements TransportInterface
        {
            /** @var list<Event> */
            public array $sent = [];

            public function send(Event $event): Result
            {
                $this->sent[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };
        $hub = SentrySdk::getCurrentHub();
        $previous = $hub->getClient();
        $hub->bindClient(ClientBuilder::create(['dsn' => 'https://key@sentry.test/1'])
            ->setTransport($transport)
            ->getClient());

        try {
            (new QueueHeartbeat('realtime'))->handle();
            (new QueueHeartbeat('default'))->handle();
        } finally {
            $hub->bindClient($previous ?? ClientBuilder::create()->getClient());
        }

        $this->assertCount(1, $transport->sent);
        $checkIn = $transport->sent[0]->getCheckIn();
        $this->assertNotNull($checkIn);
        $this->assertSame('queue-heartbeat-default', $checkIn->getMonitorSlug());
        $this->assertEquals(CheckInStatus::ok(), $checkIn->getStatus());
        $this->assertSame(5, $checkIn->getMonitorConfig()?->getFailureRecoveryThreshold());
    }
}
