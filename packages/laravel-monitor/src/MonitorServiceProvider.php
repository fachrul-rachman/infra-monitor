<?php

namespace InfraMonitor\LaravelMonitor;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class MonitorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/infra-monitor.php', 'infra-monitor');
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([SendHeartbeat::class, ProbeApplication::class]);
        if (config('infra-monitor.enabled') === true) {
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command(SendHeartbeat::class)->everyMinute()->runInBackground();
                if (config('infra-monitor.internal_checks') === true) {
                    $schedule->command(SendHeartbeat::class, ['--internal'])->everyFiveMinutes()->runInBackground();
                }
            });
        }
    }
}
