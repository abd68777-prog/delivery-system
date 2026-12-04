<?php

namespace App\Http\Controllers\Api\V1;

use App\Exports\ReportSheets;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReportRequest;
use App\Http\Resources\AbsenceResource;
use App\Http\Resources\CancelReasonResource;
use App\Http\Resources\PaymentResource;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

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

    /**
     * The same report as an Excel file, with the same filters.
     */
    public function export(ReportRequest $request, string $type, ReportSheets $sheets): BinaryFileResponse
    {
        $from = $request->from();
        $to = $request->to();
        $name = sprintf('report-%s-%s-%s.xlsx', $type, $from ?? 'start', $to ?? 'now');

        return Excel::download($sheets->make($type, $from, $to, $request->captainId()), $name, ExcelWriter::XLSX);
    }

    public function absences(ReportRequest $request): JsonResponse
    {
        $rows = $this->reports->absences($request->from(), $request->to(), $request->captainId());

        return response()->json([
            'data' => array_map(fn (array $row) => [
                'captain' => ['id' => $row['captain']->id, 'name' => $row['captain']->name, 'mobile' => $row['captain']->mobile],
                'absent_days' => $row['absent_days'],
                'absences' => AbsenceResource::collection($row['absences'])->resolve($request),
            ], $rows),
        ]);
    }

    public function payments(ReportRequest $request): JsonResponse
    {
        $report = $this->reports->payments($request->from(), $request->to(), $request->captainId());

        return response()->json([
            'data' => [
                'rows' => PaymentResource::collection($report['rows'])->resolve($request),
                'total_active' => $report['total_active'],
            ],
        ]);
    }
}
