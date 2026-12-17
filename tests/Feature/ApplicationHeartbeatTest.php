<?php

use App\Models\Application;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

const APP_HEARTBEAT_PATH = '/api/v1/application-reports';

it('accepts scoped, typed heartbeats and preserves the newest observation across retries and delays', function (): void {
    $this->freezeSecond();
    $app = Application::query()->create(['name' => 'Example', 'environment' => 'Test', 'url' => 'https://example.com']);
    $other = Application::query()->create(['name' => 'Other', 'environment' => 'Test', 'url' => 'https://example.org']);
    $token = bin2hex(random_bytes(32));
    $app->laravel_token_hash = hash('sha256', $token);
    $app->save();

    $report = [
        'schema_version' => 1,
        'report_id' => (string) Str::uuid(),
        'observed_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'package_version' => '0.1.0',
    ];

    $server = Server::query()->create(['name' => 'Server fixture', 'environment' => 'Test']);
    $serverToken = bin2hex(random_bytes(32));
    $server->agent_token_hash = hash('sha256', $serverToken);
    $server->save();
    $this->postJson(APP_HEARTBEAT_PATH, $report)->assertUnauthorized();
    $this->withToken($serverToken)->postJson(APP_HEARTBEAT_PATH, $report)->assertUnauthorized();
    $this->withToken($token)->postJson('/api/v1/server-reports', $report)->assertUnauthorized();
    $this->postJson(APP_HEARTBEAT_PATH, $report + ['application_id' => $other->id])->assertUnprocessable();
    $this->postJson(APP_HEARTBEAT_PATH, $report + ['secret' => 'synthetic-sensitive-marker'])->assertUnprocessable();
    $this->postJson(APP_HEARTBEAT_PATH, array_replace($report, ['observed_at' => now()->addMinute()->utc()->format('Y-m-d\TH:i:s\Z')]))
        ->assertUnprocessable();
    $this->postJson(APP_HEARTBEAT_PATH, $report)->assertCreated();
    $this->postJson(APP_HEARTBEAT_PATH, $report)->assertOk();
    $this->postJson(APP_HEARTBEAT_PATH, array_replace($report, ['package_version' => '0.2.0']))->assertConflict();
    $this->postJson(APP_HEARTBEAT_PATH, array_replace($report, [
        'report_id' => (string) Str::uuid(),
        'observed_at' => now()->subMinute()->utc()->format('Y-m-d\TH:i:s\Z'),
    ]))->assertCreated();

    expect($app->heartbeats()->count())->toBe(2)
        ->and($other->heartbeats()->count())->toBe(0)
        ->and($app->latestHeartbeat()->firstOrFail()->observed_at->eq(now()))->toBeTrue();
    $this->assertDatabaseCount('incidents', 0);
    $this->assertDatabaseCount('discord_deliveries', 0);
});

it('shows awaiting and stale Laravel coverage and revokes credentials without removing history', function (): void {
    $this->freezeSecond();
    $app = Application::query()->create(['name' => 'Example', 'environment' => 'Test', 'url' => 'https://example.com']);
    $this->withoutMockingConsoleOutput();
    $this->assertSame(0, $this->artisan('monitor:application-token', ['application' => $app->id]));
    $token = trim(Artisan::output());
    expect(hash('sha256', $token))->toBe($app->fresh()?->laravel_token_hash);
    $this->assertSame(0, $this->artisan('monitor:application-token', ['application' => $app->id]));
    $replacement = trim(Artisan::output());
    $this->withToken($token)->postJson(APP_HEARTBEAT_PATH, [])->assertUnauthorized();

    $admin = User::factory()->create(['admin_slot' => 1, 'auth_version' => 1, 'totp_secret' => 'test-enrollment']);
    $this->actingAs($admin)->withSession(['admin.version' => 1]);
    $url = '/applications/'.$app->id;
    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('heartbeat.status', 'Awaiting first report')->missing('application.laravel_token_hash'));

    $report = [
        'schema_version' => 1,
        'report_id' => (string) Str::uuid(),
        'observed_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'package_version' => '0.1.0',
    ];
    $this->withToken($replacement)->postJson(APP_HEARTBEAT_PATH, $report)->assertCreated();
    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->where('heartbeat.status', 'Reporting'));
    $this->travel(3)->minutes();
    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('heartbeat.status', 'Stale')->where('heartbeat.history.data.0.package_version', '0.1.0'));
    $this->post($url.'/archive')->assertRedirect('/applications');
    $this->postJson(APP_HEARTBEAT_PATH, $report)->assertUnauthorized();
    expect($app->fresh()?->laravel_token_hash)->toBeNull()
        ->and($app->heartbeats()->count())->toBe(1);
});

it('only retains approved internal statuses and presents their own freshness', function (): void {
    $this->freezeSecond();
    $app = Application::query()->create(['name' => 'Checks fixture', 'environment' => 'Test', 'url' => 'https://example.com']);
    $token = bin2hex(random_bytes(32));
    $app->laravel_token_hash = hash('sha256', $token);
    $app->save();
    $report = [
        'schema_version' => 1,
        'report_id' => (string) Str::uuid(),
        'observed_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'package_version' => '0.1.0',
        'checks' => ['database' => 'failed', 'storage' => 'ok'],
    ];
    $this->withToken($token)->postJson(APP_HEARTBEAT_PATH, array_replace($report, [
        'checks' => ['database' => 'ok'],
    ]))->assertUnprocessable();
    $this->postJson(APP_HEARTBEAT_PATH, array_replace($report, [
        'checks' => ['database' => 'synthetic-sensitive-marker', 'storage' => 'ok'],
    ]))->assertUnprocessable();
    $this->postJson(APP_HEARTBEAT_PATH, $report)->assertCreated();
    $this->postJson(APP_HEARTBEAT_PATH, $report)->assertOk();
    $heartbeat = $report;
    unset($heartbeat['checks']);
    $this->postJson(APP_HEARTBEAT_PATH, $heartbeat)->assertConflict();

    $admin = User::factory()->create(['admin_slot' => 1, 'auth_version' => 1, 'totp_secret' => 'test-enrollment']);
    $this->actingAs($admin)->withSession(['admin.version' => 1]);
    $url = '/applications/'.$app->id;
    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('heartbeat.status', 'Awaiting first report')
        ->where('internalChecks.status', 'Recent observation')
        ->where('internalChecks.history.data.0.database', 'failed')
        ->where('internalChecks.history.data.0.storage', 'ok'));
    $this->travel(15)->minutes();
    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->where('internalChecks.status', 'Stale'));
    $this->assertDatabaseCount('application_heartbeats', 0);
    $this->assertDatabaseCount('application_internal_checks', 1);
});
