<?php

namespace Tests\Feature;

use App\Jobs\QueueHeartbeat;
use App\Services\TelegramAlert;
use App\Support\PhoneMasker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class TelegramAlertsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.name' => 'Ego Delivery',
            'services.telegram.bot_token' => '123:secret-token',
            'services.telegram.chat_id' => '-100200300',
        ]);
        Http::fake(['api.telegram.org/*' => fn () => Http::response(['ok' => $this->telegramStatus === 200], $this->telegramStatus)]);
    }

    private int $telegramStatus = 200;

    #[Test]
    public function a_failed_job_is_reported_with_the_project_name_and_without_phone_numbers(): void
    {
        $this->travelTo('2026-12-19 15:00:00');

        $this->failJob();

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $text = $request['text'];

            return $request->url() === 'https://api.telegram.org/bot123:secret-token/sendMessage'
                && $request['chat_id'] === '-100200300'
                && str_starts_with($text, 'Ego Delivery | ')
                && str_contains($text, 'FailingTestJob')
                && str_contains($text, 'RuntimeException')
                && str_contains($text, '[phone]')
                && ! str_contains($text, '0944123456');
        });
    }

    #[Test]
    public function the_same_job_is_reported_again_only_after_ten_minutes(): void
    {
        $this->travelTo('2026-12-19 15:00:00');
        $this->failJob();
        $this->travelTo('2026-12-19 15:09:00');
        $this->failJob();

        Http::assertSentCount(1);

        $this->travelTo('2026-12-19 15:10:01');
        $this->failJob();

        Http::assertSentCount(2);
    }

    #[Test]
    public function an_alert_telegram_did_not_take_does_not_hold_back_the_next_one(): void
    {
        $this->telegramStatus = 502;
        $this->failJob();

        $this->telegramStatus = 200;
        $this->failJob();

        Http::assertSentCount(2);
    }

    #[Test]
    public function nothing_is_sent_without_the_bot_token_or_the_chat(): void
    {
        config(['services.telegram.chat_id' => null]);

        $this->failJob();
        $this->artisan('app:check-queue-workers')->assertSuccessful();

        Http::assertNothingSent();
    }

    #[Test]
    public function a_telegram_error_is_logged_without_the_token_and_breaks_nothing(): void
    {
        $this->telegramStatus = 401;
        $log = Log::spy();

        $this->assertFalse(app(TelegramAlert::class)->send('test'));

        $log->shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context) => $message === 'Telegram alert not sent.' && $context === ['status' => 401],
        );
    }

    #[Test]
    public function a_queue_without_a_worker_for_five_minutes_is_reported_every_hour_until_it_is_back(): void
    {
        $this->travelTo('2026-12-19 15:00:00');
        $this->heartbeat('default');
        $this->heartbeat('realtime');
        $this->artisan('app:check-queue-workers'); // starts watching

        // The realtime worker stops: its last heartbeat was at 15:00.
        $this->travelTo('2026-12-19 15:06:00');
        $this->heartbeat('default');
        $this->artisan('app:check-queue-workers')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_contains($request['text'], 'realtime')
            && ! str_contains($request['text'], 'default'));

        $this->travelTo('2026-12-19 15:30:00');
        $this->heartbeat('default');
        $this->artisan('app:check-queue-workers');
        Http::assertSentCount(1);

        $this->travelTo('2026-12-19 16:06:00');
        $this->heartbeat('default');
        $this->artisan('app:check-queue-workers');
        Http::assertSentCount(2);

        // Back: one message, then quiet.
        $this->travelTo('2026-12-19 16:10:00');
        $this->heartbeat('default');
        $this->heartbeat('realtime');
        $this->artisan('app:check-queue-workers');
        $this->artisan('app:check-queue-workers');

        Http::assertSentCount(3);
        $this->assertStringContainsString('🟢', Http::recorded()[2][0]['text']);
    }

    #[Test]
    public function the_workers_get_five_minutes_after_a_start_before_any_alert(): void
    {
        $this->travelTo('2026-12-19 15:00:00');
        $this->artisan('app:check-queue-workers'); // no heartbeat yet

        $this->travelTo('2026-12-19 15:04:00');
        $this->artisan('app:check-queue-workers');

        Http::assertNothingSent();
    }

    #[Test]
    public function every_form_of_a_syrian_mobile_is_masked(): void
    {
        foreach (['0944123456', '+963944123456', '00963944123456', '963 944 123 456', '0944-123-456', '٠٩٤٤١٢٣٤٥٦'] as $phone) {
            $this->assertSame("entry '[phone]' x", PhoneMasker::mask("entry '{$phone}' x"), $phone);
        }

        $this->assertSame('order 12345 at 2026-12-19', PhoneMasker::mask('order 12345 at 2026-12-19'));
    }

    private function failJob(): void
    {
        try {
            FailingTestJob::dispatch();
        } catch (RuntimeException) {
            // The sync queue throws the job's exception after failing it.
        }
    }

    private function heartbeat(string $queue): void
    {
        Cache::put(QueueHeartbeat::cacheKey($queue), now()->getTimestamp(), 600);
    }
}

class FailingTestJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function handle(): void
    {
        throw new RuntimeException("Duplicate entry '0944123456' for key 'customers_phone_unique'");
    }
}
