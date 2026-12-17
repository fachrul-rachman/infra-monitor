<?php

use App\Jobs\DeliverDiscordNotifications;
use App\Models\Application;
use App\Models\BackupDefinition;
use App\Models\Incident;
use App\Models\Server;
use App\Models\User;
use App\Monitoring\AssetHealth;
use App\Monitoring\DiscordWebhook;
use App\Monitoring\Health;
use App\Monitoring\IncidentLifecycle;
use App\Monitoring\ServerHeartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function alertServer(string $name = 'VPS Utama'): array
{
    $server = Server::query()->create(['name' => $name, 'environment' => 'Testing']);
    $token = bin2hex(random_bytes(32));
    $server->forceFill(['agent_token_hash' => hash('sha256', $token)])->save();

    return [$server, $token];
}

/** Sends one report, then moves a minute on so the next report is newer. */
function sendResources(string $token, ?int $cpu, int $memory = 1000, int $disk = 2000): void
{
    test()->withToken($token)->postJson('/api/v1/server-reports', [
        'schema_version' => 1,
        'report_id' => (string) Str::uuid(),
        'observed_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'agent_version' => '0.1.0',
        'resources' => ['cpu' => $cpu, 'memory' => $memory, 'disk' => $disk],
        'permission_denied' => [],
    ])->assertCreated();
    test()->travel(1)->minute();
}

it('opens a warning after five high reports, escalates, and resolves after two normal reports', function (): void {
    $this->freezeSecond();
    [$server, $token] = alertServer();

    foreach (range(1, 4) as $unused) {
        sendResources($token, 9100);
    }
    expect(Incident::query()->count())->toBe(0);

    sendResources($token, 9100);
    $incident = Incident::query()->sole();
    expect($incident->kind)->toBe('server_resource')
        ->and($incident->severity)->toBe('warning')
        ->and($incident->fingerprint)->toBe('server_resource:server:'.$server->id.':cpu')
        ->and($incident->latest_evidence['metric'])->toBe('cpu')
        ->and($incident->latest_evidence['value'])->toBe(9100);
    expect(DB::table('discord_deliveries')->where('kind', 'opened')->count())->toBe(1);

    foreach (range(1, 5) as $unused) {
        sendResources($token, 9800);
    }
    expect(Incident::query()->sole()->severity)->toBe('critical')
        ->and(Incident::query()->sole()->escalated_at)->not->toBeNull();

    sendResources($token, 3000);
    expect($incident->fresh()?->active_slot)->toBe(1);
    sendResources($token, 3000);
    expect($incident->fresh()?->resolved_at)->not->toBeNull()
        ->and($incident->fresh()?->active_slot)->toBeNull();
    expect(DB::table('discord_deliveries')->orderBy('id')->pluck('kind')->all())->toBe(['opened', 'resolved']);
    expect(Incident::query()->count())->toBe(1);
});

it('does not open or resolve on a missing reading', function (): void {
    $this->freezeSecond();
    [, $token] = alertServer();

    foreach (range(1, 4) as $unused) {
        sendResources($token, 9100);
    }
    sendResources($token, null);
    sendResources($token, 9100);
    expect(Incident::query()->count())->toBe(0);

    foreach (range(1, 4) as $unused) {
        sendResources($token, 9100);
    }
    expect(Incident::query()->sole()->active_slot)->toBe(1);

    sendResources($token, 3000);
    sendResources($token, null);
    expect(Incident::query()->sole()->active_slot)->toBe(1);
});

it('keeps one incident per resource, rolls the worst into server health and names it in the Discord notice', function (): void {
    $this->freezeSecond();
    [$server, $token] = alertServer('VPS Utama @everyone');

    foreach (range(1, 5) as $unused) {
        sendResources($token, 9100, 1000, 9600);
    }
    expect(Incident::query()->orderBy('id')->pluck('fingerprint')->all())->toBe([
        'server_resource:server:'.$server->id.':cpu', 'server_resource:server:'.$server->id.':disk',
    ]);
    expect(Incident::query()->where('fingerprint', 'like', '%:disk')->sole()->severity)->toBe('critical');
    $fresh = Server::query()->with(['latestReport', 'activeHeartbeatIncident', 'activeIncidents'])->findOrFail($server->id);
    expect(AssetHealth::server($fresh))->toBe(Health::Critical);
    expect(AssetHealth::serverStatus($fresh))->toBe('Critical incident');

    config(['monitoring.discord_enabled' => true,
        'monitoring.discord_webhook' => 'https://discord.com/api/webhooks/'.str_repeat('1', 18).'/'.str_repeat('x', 32)]);
    Http::fake();
    (new DeliverDiscordNotifications)->handle(app(DiscordWebhook::class));
    Http::assertSent(static fn ($request): bool => str_contains((string) $request['content'], 'Disk 96.0% (limit 85%)')
        && str_contains((string) $request['content'], 'VPS Utama everyone')
        && ! str_contains((string) $request['content'], '@'));
});

it('treats a stale heartbeat as Warning, and an active critical incident as Critical', function (): void {
    $this->freezeSecond();
    [$server, $token] = alertServer();
    sendResources($token, 1000);
    $this->travel(10)->minutes();

    $load = fn (): Server => Server::query()->with(['latestReport', 'activeHeartbeatIncident', 'activeIncidents'])->findOrFail($server->id);
    expect(AssetHealth::server($load()))->toBe(Health::Warning);

    ServerHeartbeat::evaluateMissingReports();
    $heartbeat = Incident::query()->sole();
    expect($heartbeat->kind)->toBe('server_heartbeat')->and($heartbeat->severity)->toBe('warning')
        ->and($heartbeat->asset)->toBe(['kind' => 'server', 'id' => $server->id, 'name' => 'VPS Utama']);
});

it('prunes resolved server incidents after 30 days and application incidents after 90', function (): void {
    $application = Application::query()->create(['name' => 'Fixture', 'environment' => 'Testing', 'url' => 'https://approved.example/health']);
    [$server] = alertServer();
    $resolved = static fn (array $subject, string $kind, string $fingerprint, int $daysAgo): int => Incident::query()->create([
        ...$subject, 'kind' => $kind, 'fingerprint' => $fingerprint, 'severity' => 'warning',
        'opened_at' => now()->subDays($daysAgo + 1), 'last_observed_at' => now()->subDays($daysAgo), 'resolved_at' => now()->subDays($daysAgo),
        'opening_evidence' => [], 'latest_evidence' => [],
    ])->id;
    $oldServer = $resolved(['server_id' => $server->id], 'server_resource', 'server_resource:server:1:cpu', 31);
    $recentServer = $resolved(['server_id' => $server->id], 'server_heartbeat', 'server_heartbeat:server:1', 10);
    $oldApplication = $resolved(['application_id' => $application->id], 'external_http', 'external_http:application:1', 40);

    ServerHeartbeat::pruneHistory();

    expect(Incident::query()->whereKey($oldServer)->exists())->toBeFalse()
        ->and(Incident::query()->whereKey($recentServer)->exists())->toBeTrue()
        ->and(Incident::query()->whereKey($oldApplication)->exists())->toBeTrue();
});

it('closes the active incidents of an archived application, server or backup without a recovery notice', function (): void {
    $admin = User::factory()->create(['admin_slot' => 1, 'auth_version' => 1, 'totp_secret' => 'test-enrollment']);
    $this->actingAs($admin)->withSession(['admin.version' => 1]);
    [$server] = alertServer();
    $application = Application::query()->create(['name' => 'Portal', 'environment' => 'Production', 'url' => 'https://portal.example.com']);
    $backup = new BackupDefinition(['name' => 'Nightly', 'environment' => 'Production', 'daily_time' => '02:00', 'timezone' => 'UTC']);
    $backup->forceFill(['schedule_since' => now(), 'next_evaluation_at' => now()->addDay()])->save();
    $at = now()->toImmutable();
    IncidentLifecycle::open('server_heartbeat', 'server_heartbeat:server:'.$server->id, ['server_id' => $server->id], 'warning', [], $at);
    IncidentLifecycle::open('external_http', 'external_http:application:'.$application->id, ['application_id' => $application->id], 'critical', [], $at);
    IncidentLifecycle::open('backup_run', 'backup_run:backup:'.$backup->id, ['backup_definition_id' => $backup->id], 'critical', [], $at);

    $this->post("/servers/{$server->id}/archive")->assertRedirect('/servers');
    $this->post("/applications/{$application->id}/archive")->assertRedirect('/applications');
    expect(Incident::query()->where('active_slot', 1)->count())->toBe(1);
    $this->post("/backups/{$backup->id}/archive")->assertRedirect('/backups');

    expect(Incident::query()->where('active_slot', 1)->count())->toBe(0)
        ->and(Incident::query()->whereNotNull('resolved_at')->count())->toBe(3)
        ->and(DB::table('discord_deliveries')->pluck('kind')->unique()->all())->toBe(['opened']);
});
