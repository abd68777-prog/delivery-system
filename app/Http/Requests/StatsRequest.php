<?php

namespace App\Http\Requests;

use App\Services\StatsService;
use Illuminate\Validation\Validator;

/**
 * The period of the statistics page: the reports' filter (work days, admin
 * only), at most a year long, since the daily curve has one entry per day.
 */
class StatsRequest extends ReportRequest
{
    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                [$first, $last] = app(StatsService::class)->period($this->from(), $this->to());

                if ($first->diffInDays($last) + 1 > StatsService::MAX_DAYS) {
                    $validator->errors()->add('to', __('validation.custom.stats_period.max', ['days' => StatsService::MAX_DAYS]));
                }
            },
        ];
    }
}
