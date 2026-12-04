<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The operations board (screen 02) for both roles. Captain balances are not
 * part of it, so nothing here is for the admin only.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, DashboardService $dashboard): JsonResponse
    {
        return new JsonResponse(['data' => $dashboard->snapshot($request)]);
    }
}
