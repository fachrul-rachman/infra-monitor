<?php

use App\Models\Application;
use App\Models\BackupDefinition;
use App\Models\ExternalObservation;
use App\Models\Incident;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

function overviewAdmin(): void
{
    $admin = User::factory()->create(['admin_slot' => 1, 'auth_version' => 1, 'totp_secret' => 'fixture']);
    test()->actingAs($admin)->withSession(['admin.version' => 1]);
}

function overviewServer(string $name, ?int $reportedMinutesAgo): Server
{
    $server = Server::query()->create(['name' => $name, 'environment' => 'Testing']);
    if ($reportedMinutesAgo !== null) {
        $server->forceFill(['agent_token_hash' => hash('sha256', $name)])->save();
        $server->reports()->create([
            'report_id' => (string) Str::uuid(), 'agent_version' => '0.1.0',
            'observed_at' => now()->subMinutes($reportedMinutesAgo), 'received_at' => now()->subMinutes($reportedMinutesAgo),
            'cpu' => 1000, 'memory' => 2000, 'disk' => 3000, 'permission_denied' => [],
        ]);
    }

    return $server;
}

function overviewBackup(string $name, string $outcome): BackupDefinition
{
    $backup = new BackupDefinition;
    $backup->forceFill([
        'name' => $name, 'environment' => 'Testing', 'daily_time' => '00:00', 'timezone' => 'UTC',
        'schedule_since' => now()->subDays(3), 'next_evaluation_at' => now()->addDay(), 'token_hash' => hash('sha256', $name),
    ])->save();
    $backup->runs()->forceCreate([
        'backup_definition_id' => $backup->id, 'run_id' => (string) Str::uuid(),
        'scheduled_for' => now()->startOfDay(), 'first_received_at' => now(), 'started_at' => now()->subMinute(),
        'finished_at' => now(), 'finished_received_at' => now(), 'outcome' => $outcome,
    ]);

    return $backup;
}

it('requires an admin session', function (): void {
    $this->get('/')->assertRedirect('/login');
});

it('shows empty counts before anything is registered', function (): void {
    overviewAdmin();

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('overview')
        ->where('counts.applications', ['healthy' => 0, 'warning' => 0, 'critical' => 0, 'unknown' => 0])
        ->where('counts.servers.unknown', 0)
        ->where('counts.backups.unknown', 0)
        ->where('attention', []));
});

it('counts assets by health and lists what needs attention, most urgent first', function (): void {
    overviewAdmin();
    $alpha = Application::query()->create(['name' => 'Alpha app', 'environment' => 'Testing', 'url' => 'https://approved.example/health']);
    Incident::query()->create([
        'application_id' => $alpha->id, 'active_slot' => 1, 'severity' => 'critical',
        'kind' => 'external_http', 'fingerprint' => 'external_http:application:'.$alpha->id,
        'opened_at' => now(), 'last_observed_at' => now(), 'opening_evidence' => [], 'latest_evidence' => [],
    ]);
    Application::query()->create(['name' => 'Zulu app', 'environment' => 'Testing', 'url' => 'https://approved.example/other']);
    Application::query()->create(['name' => 'Gone', 'environment' => 'Testing', 'url' => 'https://approved.example/gone'])
        ->forceFill(['archived_at' => now()])->save();
    overviewServer('Fresh server', 0);
    overviewServer('Stale server', 10);
    overviewServer('Unconfigured server', null);
    overviewBackup('Broken backup', 'failed');
    overviewBackup('Good backup', 'succeeded');

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('counts.applications', ['healthy' => 0, 'warning' => 0, 'critical' => 1, 'unknown' => 1])
        ->where('counts.servers', ['healthy' => 1, 'warning' => 1, 'critical' => 0, 'unknown' => 1])
        ->where('counts.backups', ['healthy' => 1, 'warning' => 0, 'critical' => 1, 'unknown' => 0])
        ->where('attention', fn ($items) => collect($items)->map(fn ($item) => $item['health'].':'.$item['name'])->all() === [
            'critical:Alpha app', 'critical:Broken backup', 'warning:Stale server',
            'unknown:Unconfigured server', 'unknown:Zulu app',
        ]));
});

it('sends the same health value to the server and backup lists', function (): void {
    overviewAdmin();
    overviewServer('Stale server', 10);
    overviewBackup('Broken backup', 'failed');

    $this->get('/servers')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('servers.data.0.health', 'warning'));
    $this->get('/backups')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('backups.data.0.health', 'critical'));
});

it('gives each asset a card with what it needs at a glance, most urgent first', function (): void {
    overviewAdmin();
    config(['monitoring.live_checks_enabled' => true]);
    overviewServer('Fresh server', 0);
    overviewServer('Stale server', 10);
    overviewServer('Unconfigured server', null);
    $server = Server::query()->where('name', 'Fresh server')->sole();
    $application = Application::query()->create(['name' => 'Portal', 'environment' => 'Production', 'url' => 'https://portal.example.com', 'server_id' => $server->id]);
    ExternalObservation::query()->forceCreate([
        'application_id' => $application->id, 'generation' => 1, 'scheduled_at' => now(), 'checked_at' => now(),
        'outcome' => 'ok', 'http_status' => 200, 'latency_ms' => 338, 'streak' => 2, 'confirmed_status' => 'healthy',
    ]);
    foreach (['web.service' => [1000, 100], 'queue.service' => [500, 50], 'idle.service' => [null, null]] as $unit => [$cpu, $memory]) {
        $component = $server->components()->create(['unit' => $unit, 'application_id' => $application->id]);
        $component->samples()->create(['observed_at' => now(), 'cpu_usec' => 0, 'memory_bytes' => $memory, 'cpu' => $cpu]);
    }
    overviewBackup('Good backup', 'succeeded');

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('cards.servers', fn ($servers) => collect($servers)->pluck('name')->all() === ['Stale server', 'Unconfigured server', 'Fresh server'])
        ->where('cards.servers.2.usage.metrics.cpu', ['value' => 1000, 'level' => 'healthy'])
        ->where('cards.servers.1.usage', null)
        ->where('cards.applications.0.latency_ms', 338)
        ->where('cards.applications.0.http_status', 200)
        ->where('cards.applications.0.usage', ['cpu' => 1500, 'memory_bytes' => 150])
        ->where('cards.backups.0.last.outcome', 'succeeded')
        ->where('cards.backups.0.timezone', 'UTC')
        ->has('cards.backups.0.next_run'));
});
