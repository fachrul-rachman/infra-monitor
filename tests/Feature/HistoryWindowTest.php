<?php

use App\Models\Application;
use App\Models\ExternalObservation;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

it('shows only the recent days of server reports and application checks', function (): void {
    $admin = User::factory()->create(['admin_slot' => 1, 'auth_version' => 1, 'totp_secret' => 'fixture']);
    $this->actingAs($admin)->withSession(['admin.version' => 1]);
    $this->freezeSecond();

    $server = Server::query()->create(['name' => 'VPS', 'environment' => 'Testing']);
    foreach ([1, 2, 4, 20] as $daysAgo) {
        $at = now()->subDays($daysAgo)->subHour();
        $server->reports()->create([
            'report_id' => (string) Str::uuid(), 'agent_version' => '0.3.0', 'observed_at' => $at, 'received_at' => $at,
            'cpu' => 1000, 'memory' => 2000, 'disk' => 3000, 'permission_denied' => [],
        ]);
    }
    $application = Application::query()->create(['name' => 'Portal', 'environment' => 'Production', 'url' => 'https://portal.example.com']);
    foreach ([1, 2, 4, 20] as $daysAgo) {
        $at = now()->subDays($daysAgo)->subHour();
        ExternalObservation::query()->forceCreate([
            'application_id' => $application->id, 'generation' => 1, 'scheduled_at' => $at, 'checked_at' => $at,
            'outcome' => 'ok', 'http_status' => 200, 'latency_ms' => 100, 'streak' => 2, 'confirmed_status' => 'healthy',
        ]);
    }

    $this->get("/servers/{$server->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('historyDays', 3)->has('reports.data', 2)->where('reports.total', 2)->where('reports.last_page', 1));
    $this->get("/applications/{$application->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('historyDays', 3)->has('history.data', 2));

    $this->get("/servers/{$server->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('series.bucket', 900)->where('series.until', now()->getTimestamp())
        ->where('series.since', now()->subDays(3)->getTimestamp())
        ->has('series.points', 2)->where('series.points.0.cpu', 1000)
        ->where('limits.cpu', ['warning' => 9000, 'critical' => 9700]));
    $this->get("/applications/{$application->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('slowMs', 3000)->has('series.points', 2)
        ->where('series.points.0.latency_ms', 100)->where('series.points.0.severity', 0));

    config(['monitoring.history_days' => 30]);
    $this->get("/servers/{$server->id}")->assertInertia(fn (AssertableInertia $page) => $page->has('reports.data', 4));
});
