<?php

namespace App\Providers;

use App\Auth\ClerkUserResolver;
use App\Enums\EntityType;
use App\Models\CancelReason;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\Relation;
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

        // Model aliases = activity log entity types (App\Enums\EntityType).
        // Add each new logged model here.
        Relation::morphMap([
            EntityType::User->value => User::class,
            EntityType::Settings->value => Setting::class,
            EntityType::CancelReason->value => CancelReason::class,
        ]);
    }
}
