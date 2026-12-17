<?php

use App\Jobs\CheckExternalApplication;
use App\Jobs\DeliverDiscordNotifications;
use App\Jobs\RecordQueueHealth;
use App\Models\Application;
use App\Models\ApplicationHeartbeat;
use App\Models\ApplicationInternalCheck;
use App\Models\DiscordDelivery;
use App\Models\ExternalObservation;
use App\Models\Incident;
use App\Models\SecurityFinding;
use App\Monitoring\BackupIncidents;
use App\Monitoring\BackupSchedule;
use App\Monitoring\DiscordWebhook;
use App\Monitoring\ServerHeartbeat;
use App\Support\AdminAccount;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(static function (): void {
    Cache::store('database')->put('foundation.scheduler', true, now()->addMinutes(3));
    RecordQueueHealth::dispatch()->onConnection('database');
})->name('foundation-heartbeat')->everyMinute()->withoutOverlapping(2);

Schedule::call(static function (): void {
    DB::table('audit_events')->where('created_at', '<', now()->subDays(90))->delete();
})->name('prune-admin-audit')->daily()->withoutOverlapping(10);

Schedule::call(ServerHeartbeat::evaluateMissingReports(...))->name('server-heartbeat')->everyMinute()->withoutOverlapping(2);

Schedule::call(ServerHeartbeat::pruneHistory(...))->name('prune-server-reports')->daily()->withoutOverlapping(10);
Schedule::call(BackupSchedule::recordMissedWindows(...))->name('record-missed-backup-windows')->everyMinute()->withoutOverlapping(2);
Schedule::call(BackupIncidents::sweep(...))->name('evaluate-backup-incidents')->everyMinute()->withoutOverlapping(2);
Schedule::call(BackupSchedule::pruneHistory(...))->name('prune-backup-history')->daily()->withoutOverlapping(10);
Schedule::command('monitor:wazuh-sync')->everyFiveMinutes()
    ->when(static fn (): bool => config()->boolean('wazuh.enabled'));

Schedule::call(SecurityFinding::pruneClosed(...))->name('prune-closed-security-findings')->daily()->withoutOverlapping(10);

Schedule::call(static function (): void {
    ApplicationHeartbeat::query()->where('received_at', '<', now()->subDays(ApplicationHeartbeat::RETENTION_DAYS))->delete();
    ApplicationInternalCheck::query()->where('received_at', '<', now()->subDays(ApplicationInternalCheck::RETENTION_DAYS))->delete();
})->name('prune-laravel-reports')->daily()->withoutOverlapping(10);

Artisan::command('monitor:dispatch', function (): void {
    if (! config()->boolean('monitoring.live_checks_enabled')) {
        return;
    }

    $seconds = config()->integer('monitoring.interval_minutes') * 60;
    $slot = intdiv(now()->getTimestamp(), $seconds) * $seconds;

    foreach (Application::query()->whereNull('archived_at')->where('external_check_enabled', true)->lazyById(100) as $application) {
        CheckExternalApplication::dispatch($application->id, $application->external_check_generation, $slot)
            ->onConnection('database');
    }
})->purpose('Queue due external application checks when live monitoring is enabled');

Schedule::command('monitor:dispatch')
    ->cron('*/'.config()->integer('monitoring.interval_minutes').' * * * *')
    ->when(static fn (): bool => config()->boolean('monitoring.live_checks_enabled'))
    ->withoutOverlapping(2);

Schedule::call(static function (): void {
    ExternalObservation::query()
        ->where('checked_at', '<', now()->subDays(config()->integer('monitoring.retention_days')))
        ->delete();
})->name('prune-external-observations')->daily()->withoutOverlapping(10);

Schedule::job(new DeliverDiscordNotifications, connection: 'database')->everyMinute();

Schedule::call(static function (): void {
    $cutoff = now()->subDays(config()->integer('monitoring.incident_retention_days'));
    Incident::query()->where('resolved_at', '<=', $cutoff)->delete();
    DiscordDelivery::query()->whereNull('incident_id')->where('created_at', '<=', $cutoff)->delete();
})->name('prune-incident-history')->daily()->withoutOverlapping(10);

Artisan::command('monitor:discord-test {--confirm}', function (DiscordWebhook $webhook): int {
    if (! $this->option('confirm') || ! config()->boolean('monitoring.discord_enabled') || $webhook->url() === null) {
        $this->error('Enable a valid Discord webhook and explicitly confirm the test.');

        return 1;
    }

    DB::transaction(static function (): void {
        DiscordDelivery::enqueue('test');
        AdminAccount::audit('discord.test_requested');
    });
    $this->info('Test notification queued.');

    return 0;
})->purpose('Queue an explicitly authorized Discord test notification');
