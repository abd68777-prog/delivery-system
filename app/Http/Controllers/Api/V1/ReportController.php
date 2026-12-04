<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReportRequest;
use App\Http\Resources\CancelReasonResource;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;

/**
 * The reports screen (SRS §4.6, screen 11), admin only. Computed on every
 * read, never cached: an order changed a minute ago is in the report.
 */
class ReportController extends Controller
{
    public function __construct(private readonly ReportService $reports) {}

    public function orders(ReportRequest $request): JsonResponse
    {
        return response()->json([
            'data' => $this->reports->orders($request->from(), $request->to(), $request->captainId()),
        ]);
    }

    public function cancellations(ReportRequest $request): JsonResponse
    {
        $report = $this->reports->cancellations($request->from(), $request->to());

        return response()->json([
            'data' => [
                'rows' => array_map(fn (array $row) => [
                    'cancel_reason' => (new CancelReasonResource($row['cancel_reason']))->resolve($request),
                    'count' => $row['count'],
                ], $report['rows']),
                'total' => $report['total'],
            ],
        ]);
    }
}
