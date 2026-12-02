<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the server's current time to every API response, so the frontend
 * never relies on the PC clock for business logic.
 */
class AddServerTime
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Server-Time', now()->toIso8601String());

        return $response;
    }
}
