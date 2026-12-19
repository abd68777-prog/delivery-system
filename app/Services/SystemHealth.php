<?php

namespace App\Services;

use App\Jobs\QueueHeartbeat;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The services the API needs to work, each checked live (openapi: health).
 * A failure is logged with its reason for the server admin; the public
 * answer only says which service failed, never why (no hosts or paths).
 */
class SystemHealth
{
    /** A heartbeat is sent every minute: older than this, no worker runs it. */
    private const HEARTBEAT_MAX_AGE_SECONDS = 300;

    /**
     * @return array{database: 'ok'|'failed', cache: 'ok'|'failed', queue: 'ok'|'failed'}
     */
    public function checks(): array
    {
        return [
            'database' => $this->run('database', fn () => $this->database()),
            'cache' => $this->run('cache', fn () => $this->cache()),
            'queue' => $this->run('queue', fn () => $this->queue()),
        ];
    }

    /** The database answers a query. */
    public function database(): void
    {
        DB::connection()->select('select 1');
    }

    /** The cache store keeps a value and gives it back. */
    public function cache(): void
    {
        $key = 'health:'.Str::random(16);
        Cache::put($key, 'ok', 10);

        if (Cache::pull($key) !== 'ok') {
            throw new RuntimeException('The cache store did not give back the value it was given.');
        }
    }

    /**
     * The queue connection answers, and a worker ran the last heartbeat of
     * each queue (App\Jobs\QueueHeartbeat): a queue that only fills up fails.
     */
    public function queue(): void
    {
        foreach (QueueHeartbeat::QUEUES as $queue) {
            Queue::size($queue);
        }

        $stale = $this->staleQueues();

        if ($stale !== []) {
            throw new RuntimeException('No recent heartbeat on: '.implode(', ', $stale).'. Check the queue workers and the scheduler.');
        }
    }

    /**
     * The queues no worker took a heartbeat from in the last five minutes.
     *
     * @return list<string>
     */
    public function staleQueues(): array
    {
        $stale = [];

        foreach (QueueHeartbeat::QUEUES as $queue) {
            $last = Cache::get(QueueHeartbeat::cacheKey($queue));

            if ($last === null || now()->getTimestamp() - (int) $last > self::HEARTBEAT_MAX_AGE_SECONDS) {
                $stale[] = $queue;
            }
        }

        return $stale;
    }

    /**
     * Disk usage for the monitoring dashboard, in percent and GiB. Numbers
     * only: the dashboard applies the thresholds, a full disk is not a failed
     * service. Null when it can't be read, so the field is left out.
     *
     * Measured on storage/, a Docker volume next to the database's (both in
     * Docker's data folder on the server), not on the image's own files.
     *
     * @return array{used_percent: float, free_gb: float, total_gb: float}|null
     */
    public function disk(): ?array
    {
        $total = @disk_total_space(storage_path());
        $free = @disk_free_space(storage_path());

        if (! $total || $free === false) {
            Log::warning('Health check: the disk usage could not be read.', ['path' => storage_path()]);

            return null;
        }

        return [
            'used_percent' => round(($total - $free) / $total * 100, 1),
            'free_gb' => round($free / 1024 ** 3, 1),
            'total_gb' => round($total / 1024 ** 3, 1),
        ];
    }

    /**
     * @param  Closure(): void  $check
     * @return 'ok'|'failed'
     */
    private function run(string $name, Closure $check): string
    {
        try {
            $check();

            return 'ok';
        } catch (Throwable $e) {
            Log::warning("Health check failed: {$name}", ['exception' => $e->getMessage()]);

            return 'failed';
        }
    }
}
