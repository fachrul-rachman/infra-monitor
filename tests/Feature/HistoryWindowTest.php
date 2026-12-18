<?php

use App\Models\Application;
use App\Models\ExternalObservation;
use App\Models\Server;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

function historyAdmin(): void
{
    $admin = User::factory()->create(['admin_slot' => 1, 'auth_version' => 1, 'totp_secret' => 'fixture']);
    test()->actingAs($admin)->withSession(['admin.version' => 1]);
}

/** 18 Dec 2026 12:00 in Jakarta, so "today" is the 18th there. */
function historyNow(): void
{
    test()->travelTo(CarbonImmutable::parse('2026-12-18 05:00:00', 'UTC'));
}

function historyServer(array $times): Server
{
    $server = Server::query()->create(['name' => 'VPS', 'environment' => 'Testing']);
    foreach ($times as $time) {
        $at = CarbonImmutable::parse($time, 'UTC');
        $server->reports()->create([
            'report_id' => (string) Str::uuid(), 'agent_version' => '0.4.0', 'observed_at' => $at, 'received_at' => $at,
            'cpu' => 1000, 'memory' => 2000, 'disk' => 3000, 'permission_denied' => [],
        ]);
    }

    return $server;
}

it('lists the newest ten reports and filters them by Jakarta days', function (): void {
    historyAdmin();
    historyNow();
    $server = historyServer([
        '2026-12-18 03:00:00', '2026-12-17 10:00:00', '2026-12-16 20:00:00', '2026-12-15 10:00:00',
        ...array_map(static fn (int $minute): string => '2026-12-14 08:'.str_pad((string) $minute, 2, '0', STR_PAD_LEFT).':00', range(0, 7)),
    ]);

    $this->get("/servers/{$server->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('range', ['from' => null, 'to' => null])->has('reports.data', 10)
        ->where('reports.total', 12)->where('reports.last_page', 2)
        ->where('reports.data.0.observed_at', '2026-12-18T03:00:00+00:00'));

    // 17 Dec in Jakarta runs from 16 Dec 17:00 UTC to 17 Dec 17:00 UTC.
    $this->get("/servers/{$server->id}?from=2026-12-17&to=2026-12-17")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('range', ['from' => '2026-12-17', 'to' => '2026-12-17'])->where('reports.total', 2));
    $this->get("/servers/{$server->id}?from=2026-12-15")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('reports.total', 4)->where('reports.next_page_url', null));
    $this->get("/servers/{$server->id}?from=2026-12-01&to=2026-12-31")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('reports.total', 12)->where('reports.next_page_url', fn ($url) => str_contains((string) $url, 'from=2026-12-01')));
    $this->get("/servers/{$server->id}?from=garbage&to=2026-02-31")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('range', ['from' => null, 'to' => null])->where('reports.total', 12));
});

it('filters external check history the same way and keeps the signal tables to the recent days', function (): void {
    historyAdmin();
    historyNow();
    $application = Application::query()->create(['name' => 'Portal', 'environment' => 'Production', 'url' => 'https://portal.example.com']);
    foreach (['2026-12-18 03:00:00', '2026-12-17 10:00:00', '2026-12-10 10:00:00'] as $time) {
        ExternalObservation::query()->forceCreate([
            'application_id' => $application->id, 'generation' => 1, 'scheduled_at' => $time, 'checked_at' => $time,
            'outcome' => 'ok', 'http_status' => 200, 'latency_ms' => 100, 'streak' => 2, 'confirmed_status' => 'healthy',
        ]);
    }

    $this->get("/applications/{$application->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('history.total', 3)->where('historyDays', 3));
    $this->get("/applications/{$application->id}?from=2026-12-17&to=2026-12-17")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('history.total', 1)->where('range.from', '2026-12-17'));
});

it('sends chart data that starts at the first reading and fills the window', function (): void {
    historyAdmin();
    historyNow();
    $server = historyServer(['2026-12-17 10:00:00', '2026-12-17 10:20:00', '2026-12-10 10:00:00']);
    $application = Application::query()->create(['name' => 'Portal', 'environment' => 'Production', 'url' => 'https://portal.example.com']);
    ExternalObservation::query()->forceCreate([
        'application_id' => $application->id, 'generation' => 1, 'scheduled_at' => '2026-12-18 03:00:00', 'checked_at' => '2026-12-18 03:00:00',
        'outcome' => 'ok', 'http_status' => 200, 'latency_ms' => 100, 'streak' => 2, 'confirmed_status' => 'healthy',
    ]);
    $first = CarbonImmutable::parse('2026-12-17 10:00:00', 'UTC')->getTimestamp();

    $this->get("/servers/{$server->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('series.bucket', 900)->where('series.until', now()->getTimestamp())
        ->where('series.since', intdiv($first, 900) * 900)
        ->has('series.points', 2)->where('series.points.0.cpu', 1000)
        ->where('limits.cpu', ['warning' => 9000, 'critical' => 9700]));
    $this->get("/applications/{$application->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('slowMs', 3000)->has('series.points', 1)
        ->where('series.points.0.latency_ms', 100)->where('series.points.0.severity', 0));
});

it('gives the overview a 24-hour chart per server and application', function (): void {
    historyAdmin();
    historyNow();
    historyServer(['2026-12-18 04:00:00', '2026-12-18 04:20:00', '2026-12-16 04:00:00']);

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('cards.servers.0.series.until', now()->getTimestamp())
        ->where('cards.servers.0.series.since', CarbonImmutable::parse('2026-12-18 04:00:00', 'UTC')->getTimestamp())
        ->has('cards.servers.0.series.points', 2)
        ->where('limits.memory', ['warning' => 9000, 'critical' => 9500])->where('slowMs', 3000));
});
