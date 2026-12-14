<?php

namespace App\Services;

use App\Enums\ActivityEvent;
use App\Enums\EntityType;
use App\Enums\OfficeShareMode;
use App\Events\SettingsUpdated;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\Setting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Typed access to the operational settings (SRS §4.7).
 *
 * All rows are read once and cached; the cache is cleared after a change is
 * committed. The cached value is also memoized for the current request (or
 * queued job), so a list that reads settings for each row hits the cache
 * store once, not once per row. A key missing from the database falls back to
 * config('settings.defaults'). Changes apply to new orders only, because each
 * order keeps its own fee and office share.
 */
class SettingsService
{
    private const CACHE_KEY = 'settings';

    private const LOGO_DISK = 'public';

    private const LOGO_DIRECTORY = 'logo';

    public function __construct(private readonly ActivityLogger $logger) {}

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        /** @var array<string, mixed> $stored */
        $stored = Cache::memo()->rememberForever(
            self::CACHE_KEY,
            fn () => Setting::query()->pluck('value', 'key')->all(),
        );

        /** @var array<string, mixed> $defaults */
        $defaults = config('settings.defaults', []);

        return array_merge($defaults, $stored);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }

    public function officeName(): ?string
    {
        return $this->nullableString('office_name');
    }

    public function officePhone(): ?string
    {
        return $this->nullableString('office_phone');
    }

    public function officeLogoPath(): ?string
    {
        return $this->nullableString('office_logo_path');
    }

    /** New Syrian pounds. */
    public function defaultFee(): int
    {
        return (int) $this->get('default_fee', 0);
    }

    /** New Syrian pounds. */
    public function defaultOfficeShare(): int
    {
        return (int) $this->get('default_office_share', 0);
    }

    public function officeShareMode(): OfficeShareMode
    {
        return OfficeShareMode::tryFrom((string) $this->get('office_share_mode')) ?? OfficeShareMode::Fixed;
    }

    /** Whole percent, 0-100. */
    public function officeSharePercent(): int
    {
        return (int) $this->get('office_share_percent', 0);
    }

    /**
     * The office share of a new order with this fee, and the percentage it
     * was taken at (null for a fixed amount). Both are kept on the order.
     *
     * @return array{share: int, percent: int|null}
     */
    public function officeShareFor(int $fee): array
    {
        if ($this->officeShareMode() === OfficeShareMode::Percent) {
            $percent = $this->officeSharePercent();

            return ['share' => Order::percentShare($fee, $percent), 'percent' => $percent];
        }

        return ['share' => $this->defaultOfficeShare(), 'percent' => null];
    }

    public function maxOpenOrdersPerCaptain(): int
    {
        return (int) $this->get('max_open_orders_per_captain', 2);
    }

    /** "HH:MM" in Asia/Damascus. */
    public function workDayStart(): string
    {
        return (string) $this->get('work_day_start', '06:00');
    }

    public function invoiceShowOldCurrency(): bool
    {
        return (bool) $this->get('invoice_show_old_currency', false);
    }

    public function alertSoundEnabled(): bool
    {
        return (bool) $this->get('alert_sound_enabled', true);
    }

    public function waitingAlertMinutes(): int
    {
        return (int) $this->get('waiting_alert_minutes', 10);
    }

    public function lateAlertMinutes(): int
    {
        return (int) $this->get('late_alert_minutes', 60);
    }

    /**
     * Save the given settings. Only keys whose value changed are written and
     * logged (one activity log entry with before/after of those keys).
     *
     * @param  array<string, mixed>  $values  Already validated.
     * @return array<string, mixed> The keys that changed, with their new values.
     */
    public function update(array $values): array
    {
        return DB::transaction(function () use ($values) {
            $current = $this->all();
            [$before, $after] = ActivityLogger::diff(
                array_intersect_key($current, $values),
                $values,
            );

            if ($after === []) {
                return [];
            }

            foreach ($after as $key => $value) {
                Setting::query()->updateOrCreate(
                    ['key' => $key],
                    ['value' => $value, 'updated_by' => Auth::id()],
                );
            }

            $this->logger->logFor(EntityType::Settings, null, ActivityEvent::Updated, $before, $after);

            DB::afterCommit(fn () => $this->flush());
            event(new SettingsUpdated);

            return $after;
        });
    }

    /**
     * Store a new office logo on the public disk and save its path (logged
     * like any other setting). Old logo files are kept, so an old log entry
     * still points to a file.
     */
    public function replaceLogo(UploadedFile $logo): void
    {
        $path = $logo->store(self::LOGO_DIRECTORY, self::LOGO_DISK);

        if ($path === false) {
            throw new RuntimeException('The office logo could not be stored.');
        }

        try {
            $this->update(['office_logo_path' => $path]);
        } catch (Throwable $e) {
            Storage::disk(self::LOGO_DISK)->delete($path);

            throw $e;
        }
    }

    public function officeLogoUrl(): ?string
    {
        $path = $this->officeLogoPath();

        return $path === null ? null : Storage::disk(self::LOGO_DISK)->url($path);
    }

    /**
     * The last logged change to the settings: who made it, and when. Null
     * while the settings still hold their seeded values.
     */
    public function lastChange(): ?ActivityLog
    {
        return ActivityLog::query()
            ->with('user')
            ->where('entity_type', EntityType::Settings)
            ->latest('id')
            ->first();
    }

    public function flush(): void
    {
        Cache::memo()->forget(self::CACHE_KEY);
    }

    private function nullableString(string $key): ?string
    {
        $value = $this->get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
