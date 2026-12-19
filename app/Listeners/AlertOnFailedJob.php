<?php

namespace App\Listeners;

use App\Services\TelegramAlert;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Str;

/**
 * A job that failed for good (no retries left) is reported on Telegram, once
 * every ten minutes per job class: a broken Reverb fails every broadcast and
 * must not flood the chat. The full error is in Sentry and the Laravel log.
 */
class AlertOnFailedJob
{
    public const REPEAT_MINUTES = 10;

    public function __construct(private readonly TelegramAlert $telegram) {}

    public function handle(JobFailed $event): void
    {
        $job = $event->job->resolveName();

        $this->telegram->throttled(
            'job-failed:'.$job,
            self::REPEAT_MINUTES * 60,
            __('alerts.job_failed', [
                'job' => class_basename($job),
                'queue' => $event->job->getQueue(),
                'reason' => class_basename($event->exception).': '.Str::limit($event->exception->getMessage(), 300),
                'time' => now()->format('Y-m-d H:i'),
                'minutes' => self::REPEAT_MINUTES,
            ]),
        );
    }
}
