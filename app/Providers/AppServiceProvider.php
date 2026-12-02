<?php

namespace App\Providers;

use App\Auth\ClerkUserResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The "clerk" guard: Bearer token from Clerk, verified on every request.
        Auth::viaRequest('clerk', fn ($request) => $this->app->make(ClerkUserResolver::class)($request));
    }
}
