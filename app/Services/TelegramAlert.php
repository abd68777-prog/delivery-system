<?php

namespace App\Services;

use App\Support\PhoneMasker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Alerts for the server admin, sent to the office's monitoring bot on
 * Telegram (TELEGRAM_BOT_TOKEN, TELEGRAM_CHAT_ID). Nothing is sent when they
 * are empty. Sent right away, never queued: a broken queue is one of the
 * things it reports. A failed send is logged and never breaks the caller.
 */
class TelegramAlert
{
    private const MAX_LENGTH = 3500;

    public function enabled(): bool
    {
        return filled(config('services.telegram.bot_token')) && filled(config('services.telegram.chat_id'));
    }

    /**
     * Send at most one alert per $key every $seconds; the others are dropped.
     */
    public function throttled(string $key, int $seconds, string $text): void
    {
        if (! $this->enabled()) {
            return;
        }

        $cacheKey = "telegram-alert:{$key}";

        try {
            if (! Cache::add($cacheKey, true, $seconds)) {
                return;
            }
        } catch (Throwable) {
            // No cache: send it rather than lose it.
        }

        // Not delivered (Telegram unreachable): the next one is tried again.
        if (! $this->send($text)) {
            rescue(fn () => Cache::forget($cacheKey), report: false);
        }
    }

    /**
     * The project name first (the bot reports for several projects), phone
     * numbers hidden.
     */
    public function send(string $text): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $text = Str::limit(PhoneMasker::mask(config('app.name').' | '.$text), self::MAX_LENGTH);

        try {
            $response = Http::timeout(5)->asForm()->post(
                'https://api.telegram.org/bot'.config('services.telegram.bot_token').'/sendMessage',
                [
                    'chat_id' => config('services.telegram.chat_id'),
                    'text' => $text,
                    'disable_web_page_preview' => 'true',
                ],
            );

            if ($response->successful()) {
                return true;
            }

            // The URL holds the bot token: only the status goes to the log.
            Log::warning('Telegram alert not sent.', ['status' => $response->status()]);
        } catch (Throwable $e) {
            Log::warning('Telegram alert not sent.', ['exception' => $e::class]);
        }

        return false;
    }
}
