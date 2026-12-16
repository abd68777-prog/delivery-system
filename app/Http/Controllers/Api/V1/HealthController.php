<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Services\SystemHealth;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    /**
     * Public check that the server and the services it needs work (openapi:
     * health). Any failed service answers 503 SERVICE_UNAVAILABLE, naming it.
     * The disk is information only: it never changes the status.
     */
    public function __invoke(SystemHealth $health): JsonResponse
    {
        $checks = $health->checks();
        $failed = array_keys(array_filter($checks, fn (string $result) => $result !== 'ok'));

        if ($failed !== []) {
            $names = array_map(fn (string $check) => __("health.{$check}"), $failed);

            throw new ApiException(
                ErrorCode::ServiceUnavailable,
                context: ['checks' => $checks],
                replace: ['services' => implode(__('health.separator'), $names)],
            );
        }

        $disk = $health->disk();

        return response()->json([
            'data' => [
                'status' => 'ok',
                'server_time' => now()->toIso8601String(),
                'checks' => $disk === null ? $checks : [...$checks, 'disk' => $disk],
            ],
        ]);
    }
}
