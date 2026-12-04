<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReportRequest;
use App\Services\StatsService;
use Illuminate\Http\JsonResponse;

/**
 * The admin's statistics page: the same period filter and permission as the
 * reports (reports.view), never cached.
 */
class StatsController extends Controller
{
    public function __invoke(ReportRequest $request, StatsService $stats): JsonResponse
    {
        return new JsonResponse(['data' => $stats->snapshot($request->from(), $request->to())]);
    }
}
