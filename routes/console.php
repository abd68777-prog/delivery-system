<?php

use App\Jobs\QueueHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

foreach (QueueHeartbeat::QUEUES as $queue) {
    Schedule::job(new QueueHeartbeat($queue), $queue)->everyMinute();
}

// Telegram alert when a queue has no worker (App\Console\Commands\CheckQueueWorkersCommand).
// In the scheduler's own process, a second of work, never on a queue.
Schedule::call(fn () => Artisan::call('app:check-queue-workers'))
    ->name('check-queue-workers')
    ->everyMinute()
    ->withoutOverlapping();
