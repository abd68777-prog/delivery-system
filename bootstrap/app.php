<?php

use App\Enums\ErrorCode;
use App\Exceptions\ApiException;
use App\Http\Middleware\AddServerTime;
use App\Http\Middleware\ThrottleApi;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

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

        // The "api" rate limiter (AppServiceProvider), global so it runs before
        // authentication: requests with a bad token are counted too. The
        // health check is not limited.
        $middleware->append(ThrottleApi::class.':api');

        // Sign-in happens in the frontend with Clerk: there is no login page to
        // redirect guests to, they always get a 401 { message, code }.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Unexpected errors go to Sentry when SENTRY_LARAVEL_DSN is set.
        Integration::handles($exceptions);

        $exceptions->dontReport([ApiException::class]);

        $isApi = fn (Request $request): bool => $request->is('api/*', 'broadcasting/*');

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $isApi($request) || $request->expectsJson(),
        );

        // Every API error is { message, code, errors?, context? } with an Arabic
        // message that says the reason and what to do (openapi: Error).
        $exceptions->render(function (ValidationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return ApiException::response(ErrorCode::ValidationFailed, errors: $e->errors());
            }
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($isApi) {
            if ($isApi($request)) {
                return ApiException::response(ErrorCode::Unauthenticated);
            }
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }

            $code = match (true) {
                $e instanceof AccessDeniedHttpException => ErrorCode::Forbidden,
                $e instanceof NotFoundHttpException => ErrorCode::NotFound,
                $e instanceof MethodNotAllowedHttpException => ErrorCode::MethodNotAllowed,
                $e instanceof TooManyRequestsHttpException => ErrorCode::TooManyRequests,
                default => null,
            };

            if ($code === null) {
                return null;
            }

            return ApiException::response($code)->withHeaders($e->getHeaders());
        });

        // Unexpected errors: keep the debug page in development, never leak
        // details in production.
        $exceptions->render(function (Throwable $e, Request $request) use ($isApi) {
            if ($isApi($request) && ! config('app.debug') && ! $e instanceof HttpExceptionInterface) {
                return ApiException::response(ErrorCode::ServerError);
            }
        });
    })->create();
