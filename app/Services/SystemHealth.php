<?php

namespace App\Services;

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
    /** The queues the workers read (docker-compose.prod.yml). */
    private const QUEUES = ['default', 'realtime'];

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

    /** The queue connection answers for each queue the workers read. */
    public function queue(): void
    {
        foreach (self::QUEUES as $queue) {
            Queue::size($queue);
        }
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
