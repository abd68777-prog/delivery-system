<?php

namespace App\Http\Resources;

use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * All settings, for the admin's settings screen (openapi: Settings).
 *
 * @property SettingsService $resource
 */
class SettingsResource extends JsonResource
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
        $last = $settings->lastChange();

        return [
            'office_name' => $settings->officeName(),
            'office_phone' => $settings->officePhone(),
            'office_logo_url' => $settings->officeLogoUrl(),
            'default_fee' => $settings->defaultFee(),
            'default_office_share' => $settings->defaultOfficeShare(),
            'office_share_mode' => $settings->officeShareMode()->value,
            'office_share_percent' => $settings->officeSharePercent(),
            'max_open_orders_per_captain' => $settings->maxOpenOrdersPerCaptain(),
            'work_day_start' => $settings->workDayStart(),
            'invoice_show_old_currency' => $settings->invoiceShowOldCurrency(),
            'alert_sound_enabled' => $settings->alertSoundEnabled(),
            'waiting_alert_minutes' => $settings->waitingAlertMinutes(),
            'late_alert_minutes' => $settings->lateAlertMinutes(),
            'updated_by' => $last?->user === null ? null : [
                'id' => $last->user->id,
                'name' => $last->user->name,
            ],
            'updated_at' => $last?->created_at,
        ];
    }
}
