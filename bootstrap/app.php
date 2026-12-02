<?php

use App\Exceptions\ApiException;
use App\Http\Middleware\AddServerTime;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Private channels authorize with the same Clerk Bearer token: POST /broadcasting/auth
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['middleware' => ['api', 'auth:clerk']],
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global, so it also covers responses from auth failures (401/403).
        $middleware->append(AddServerTime::class);

        // Sign-in happens in the frontend with Clerk: there is no login page to
        // redirect guests to, they always get a 401 { code, message }.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([ApiException::class]);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Every API error is { code, message } with an Arabic message
        // (validation errors keep Laravel's { message, errors } shape).
        $isApi = fn (Request $request) => $request->is('api/*', 'broadcasting/*');

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return (new ApiException(401, 'UNAUTHENTICATED'))->render();
            }
        });

        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return (new ApiException(403, 'FORBIDDEN'))->render();
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return (new ApiException(404, 'NOT_FOUND'))->render();
            }
        });
    })->create();
