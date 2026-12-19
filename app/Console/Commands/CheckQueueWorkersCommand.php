<?php

namespace App\Console\Commands;

use App\Jobs\QueueHeartbeat;
use App\Services\SystemHealth;
use App\Services\TelegramAlert;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Run by the scheduler every minute (routes/console.php), not by a worker: it
 * tells the admin on Telegram when a queue has had no worker for five minutes
 * (same rule as /health), again every hour while it lasts, and once when it
 * is back. A stopped scheduler is reported by Sentry Crons instead.
 */
#[Signature('app:check-queue-workers')]
#[Description('Alert on Telegram when a queue has no running worker, and when it is back.')]
class CheckQueueWorkersCommand extends Command
{
    /** After a start (empty cache), the workers get this long to send a heartbeat. */
    private const STARTUP_GRACE_SECONDS = 300;

    private const REPEAT_SECONDS = 3600;

    private const WATCHING_SINCE_KEY = 'queue-workers:watching-since';

    public function handle(SystemHealth $health, TelegramAlert $telegram): int
    {
        $now = now()->getTimestamp();
        Cache::add(self::WATCHING_SINCE_KEY, $now, now()->addDays(30));

        if ($now - (int) Cache::get(self::WATCHING_SINCE_KEY, $now) < self::STARTUP_GRACE_SECONDS) {
            return self::SUCCESS;
        }

        $stale = $health->staleQueues();

        foreach (QueueHeartbeat::QUEUES as $queue) {
            $alertedKey = "queue-workers:alerted:{$queue}";
            $alertedAt = Cache::get($alertedKey);

            if (in_array($queue, $stale, true)) {
                // Not sent (Telegram unreachable): tried again next minute.
                if (($alertedAt === null || $now - (int) $alertedAt >= self::REPEAT_SECONDS)
                    && $telegram->send(__('alerts.workers_stopped', ['queue' => $queue]))) {
                    Cache::forever($alertedKey, $now);
                }
            } elseif ($alertedAt !== null) {
                $telegram->send(__('alerts.workers_back', ['queue' => $queue]));
                Cache::forget($alertedKey);
            }
        }

        return self::SUCCESS;
    }
}
