<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListActivityLogsRequest;
use App\Http\Resources\ActivityLogCollection;
use App\Models\ActivityLog;
use App\Support\WorkDay;

/**
 * The activity log screen (SRS §4.8, screen 14), admin only. Read only:
 * there is no endpoint to change or delete a line, not even for the admin.
 */
class ActivityLogController extends Controller
{
    public function __invoke(ListActivityLogsRequest $request, WorkDay $workDay): ActivityLogCollection
    {
        $from = $request->validated('from');
        $to = $request->validated('to');

        $logs = ActivityLog::query()
            ->with('user')
            ->when($request->has('order_number'), fn ($q) => $q->where('order_number', $request->integer('order_number')))
            ->when($request->has('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($request->has('entity_type'), fn ($q) => $q->where('entity_type', $request->validated('entity_type')))
            ->when($request->has('event'), fn ($q) => $q->where('event', $request->validated('event')))
            ->when(is_string($from), fn ($q) => $q->where('created_at', '>=', $workDay->rangeFor($from)[0]))
            ->when(is_string($to), fn ($q) => $q->where('created_at', '<', $workDay->rangeFor($to)[1]))
            ->orderByDesc('id') // newest first
            ->paginate($request->perPage());

        return new ActivityLogCollection($logs);
    }
}
