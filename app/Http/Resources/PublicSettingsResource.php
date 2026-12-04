<?php

namespace App\Http\Resources;

use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Only what the daily work screens need, for both roles (openapi:
 * PublicSettings), including the office name and logo for every screen.
 * No office share, nothing admin-only.
 *
 * @property SettingsService $resource
 */
class PublicSettingsResource extends JsonResource
{
    public function __construct(SettingsService $settings)
    {
        parent::__construct($settings);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $settings = $this->resource;

        return [
            'office_name' => $settings->officeName(),
            'office_logo_url' => $settings->officeLogoUrl(),
            'default_fee' => $settings->defaultFee(),
            'max_open_orders_per_captain' => $settings->maxOpenOrdersPerCaptain(),
            'work_day_start' => $settings->workDayStart(),
            'alert_sound_enabled' => $settings->alertSoundEnabled(),
            'waiting_alert_minutes' => $settings->waitingAlertMinutes(),
            'late_alert_minutes' => $settings->lateAlertMinutes(),
        ];
    }
}
