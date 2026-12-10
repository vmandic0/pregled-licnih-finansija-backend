<?php

namespace App\Providers;

use App\Models\Transakcija;
use App\Observers\TransakcijaObserver;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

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
        Transakcija::observe(TransakcijaObserver::class);
        RateLimiter::for('login', function (Request $request): Limit {
            return Limit::perMinute(5)->by(
                strtolower((string) $request->input('email')).'|'.$request->ip()
            );
        });

        RateLimiter::for('register', function (Request $request): Limit {
            return Limit::perHour(10)->by($request->ip());
        });

        RateLimiter::for('password-reset', function (Request $request): Limit {
            return Limit::perMinute(3)->by($request->ip());
        });

        RateLimiter::for('password-change', function (Request $request): Limit {
            return Limit::perMinute(5)->by('password-change|'.$request->user()->getAuthIdentifier());
        });

        RateLimiter::for('authenticated-api', function (Request $request): Limit {
            return Limit::perMinute(60)->by(
                (string) $request->user()->getAuthIdentifier()
            );
        });

        $this->configureDefaults();
  
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // Isti zahtevi u svim okruzenjima i na frontendu (PasswordRules.jsx). Provera procurelih
        // lozinki zove spoljni servis, pa se preskace u testovima.
        Password::defaults(function (): Password {
            $rule = Password::min(12)->mixedCase()->letters()->numbers()->symbols();

            return app()->runningUnitTests() ? $rule : $rule->uncompromised();
        });
    }
}
