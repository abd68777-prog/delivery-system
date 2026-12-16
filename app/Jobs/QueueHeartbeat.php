<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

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

    public function __construct(private readonly string $queueName) {}

    /** One key per queue: a live worker on one never hides a dead one on the other. */
    public static function cacheKey(string $queueName): string
    {
        return "queue:heartbeat:{$queueName}";
    }

    public function handle(): void
    {
        Cache::put(self::cacheKey($this->queueName), now()->getTimestamp(), self::KEEP_SECONDS);
    }
}
