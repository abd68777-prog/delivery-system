<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The "api" rate limit, which counts requests in the cache store. When that
 * store is down every request fails here first, so GET /api/v1/health is let
 * through without counting: it can then say the cache is down instead of
 * answering a bare 500. Every other request keeps the normal limit.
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
        if ($request->is(self::HEALTH_PATH) && ! $this->limiterAnswers()) {
            return $next($request);
        }

        // The same arguments as received: the parent picks the named limiter
        // ("api") only when it is given exactly three.
        return parent::handle(...func_get_args());
    }

    private function limiterAnswers(): bool
    {
        try {
            $this->limiter->attempts('health:limiter-probe');

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
