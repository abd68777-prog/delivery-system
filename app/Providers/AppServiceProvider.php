<?php

namespace App\Providers;

use App\Auth\ClerkUserResolver;
use App\Enums\EntityType;
use App\Enums\Permission;
use App\Models\Area;
use App\Models\CancelReason;
use App\Models\Captain;
use App\Models\CaptainAbsence;
use App\Models\CaptainPayment;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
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
        // Outside production a lazily loaded relation (an N+1 query) or an
        // attribute that is not fillable throws, so the tests catch them.
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // migrate:fresh, db:wipe and the like refuse to run on the real data.
        DB::prohibitDestructiveCommands($this->app->isProduction());

        // The "clerk" guard: Bearer token from Clerk, verified on every request.
        Auth::viaRequest('clerk', fn ($request) => $this->app->make(ClerkUserResolver::class)($request));

        // Every date in a JSON response is ISO-8601 in the office time zone with
        // its offset ("2026-11-30T14:30:00+03:00"), like X-Server-Time, never UTC "Z".
        Date::serializeUsing(fn (CarbonInterface $date) => $date->copy()
            ->setTimezone((string) config('app.timezone'))
            ->toIso8601String());

        // Sign-in, lockout after failed attempts and sessions are handled by Clerk.
        // The API itself is rate limited per IP; the office shares one IP, so
        // the limit is generous (several devices polling and working together).
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute((int) config('app.api_rate_limit'))
            ->by($request->ip()));

        RateLimiter::for('search', fn (Request $request) => Limit::perMinute((int) config('app.search_rate_limit'))
            ->by('search:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // One Gate per permission of the SRS §4.2 matrix (App\Enums\Permission).
        foreach (Permission::cases() as $permission) {
            Gate::define($permission->value, fn (User $user) => $user->hasPermission($permission));
        }

        // Model aliases = activity log entity types (App\Enums\EntityType).
        // Add each new logged model here.
        Relation::morphMap([
            EntityType::User->value => User::class,
            EntityType::Settings->value => Setting::class,
            EntityType::CancelReason->value => CancelReason::class,
            EntityType::Area->value => Area::class,
            EntityType::Customer->value => Customer::class,
            EntityType::Address->value => CustomerAddress::class,
            EntityType::Captain->value => Captain::class,
            EntityType::Absence->value => CaptainAbsence::class,
            EntityType::Order->value => Order::class,
            EntityType::Payment->value => CaptainPayment::class,
        ]);
    }
}
