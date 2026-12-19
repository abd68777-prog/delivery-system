<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Sentry\CheckInStatus;
use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;

use function Sentry\captureCheckIn;

/**
 * Proof that a worker is taking jobs from a queue: sent to each queue every
 * minute (routes/console.php), it leaves the time it ran in the cache. It must
 * stay ShouldQueue, or the scheduler would run it itself and the time would
 * stay fresh with every worker dead.
 */
class QueueHeartbeat implements ShouldQueue
{
    use Queueable;

    /** The queues the workers read (docker-compose.prod.yml). */
    public const QUEUES = ['default', 'realtime'];

    private const KEEP_SECONDS = 600;

    private const MISSED_MINUTES_BEFORE_ALERT = 5;

    public function __construct(private readonly string $queueName) {}

    /** One key per queue: a live worker on one never hides a dead one on the other. */
    public static function cacheKey(string $queueName): string
    {
        return "queue:heartbeat:{$queueName}";
    }

    /**
     * The one Sentry Crons monitor (the free plan has one). On "default": only
     * the queue service reads it. "realtime" is served by the queue service
     * too, so a stopped realtime service alone does not stop the broadcasts.
     */
    public const MONITOR_QUEUE = 'default';

    public const MONITOR_SLUG = 'queue-heartbeat-default';

    public function handle(): void
    {
        Cache::put(self::cacheKey($this->queueName), now()->getTimestamp(), self::KEEP_SECONDS);

        if ($this->queueName !== self::MONITOR_QUEUE) {
            return;
        }

        // Checked in from the worker, not the scheduler: Sentry alerts when
        // either one stops. Five missed minutes in a row (as /health), so a
        // deploy restart does not raise an issue. Nothing is sent without a DSN.
        captureCheckIn(
            slug: self::MONITOR_SLUG,
            status: CheckInStatus::ok(),
            monitorConfig: new MonitorConfig(
                MonitorSchedule::crontab('* * * * *'),
                checkinMargin: 1,
                maxRuntime: 1,
                timezone: config('app.timezone'),
                failureIssueThreshold: self::MISSED_MINUTES_BEFORE_ALERT,
                recoveryThreshold: 1,
            ),
        );
    }
}
