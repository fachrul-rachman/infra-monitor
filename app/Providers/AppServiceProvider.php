<?php

namespace App\Providers;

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
        $this->configureDefaults();

        RateLimiter::for('server-reports', static function (Request $request): array {
            return [
                Limit::perMinute(120)->by('server-source:'.$request->ip()),
                Limit::perMinute(12)->by('server-token:'.hash('sha256', $request->bearerToken() ?? '')),
            ];
        });

        RateLimiter::for('application-reports', static function (Request $request): array {
            return [
                Limit::perMinute(120)->by('application-source:'.$request->ip()),
                Limit::perMinute(12)->by('application-token:'.hash('sha256', $request->bearerToken() ?? '')),
            ];
        });

        RateLimiter::for('backup-events', static function (Request $request): array {
            return [
                Limit::perMinute(120)->by('backup-source:'.$request->ip()),
                Limit::perMinute(12)->by('backup-token:'.hash('sha256', $request->bearerToken() ?? '')),
            ];
        });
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

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
