<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "api" rate limit on every request except GET /api/v1/health: the
 * monitoring must always get an answer, and the limit counts in the cache
 * store, so with the cache down it would answer 500 before the health check
 * could say so.
 */
class ThrottleApi extends ThrottleRequests
{
    private const HEALTH_PATH = 'api/v1/health';

    /**
     * @param  Request  $request
     * @param  int|string  $maxAttempts
     * @param  float|int  $decayMinutes
     * @param  string  $prefix
     */
    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = ''): Response
    {
        if ($request->is(self::HEALTH_PATH)) {
            return $next($request);
        }

        // The same arguments as received: the parent picks the named limiter
        // ("api") only when it is given exactly three.
        return parent::handle(...func_get_args());
    }
}
