<?php

use App\Jobs\CheckExternalApplication;
use App\Models\Application;
use App\Models\ExternalObservation;
use App\Models\User;
use App\Monitoring\CheckOutcome;
use App\Monitoring\ExternalCheckStatus;
use App\Monitoring\ExternalProbe;
use App\Monitoring\ProbeResult;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

function monitoredTestApplication(): Application
{
    return Application::query()->create([
        'name' => 'Check fixture',
        'environment' => 'Testing',
        'url' => 'https://approved.example/health',
    ])->refresh();
}

it('queues only active applications through the database queue after live checks are enabled', function (): void {
    Queue::fake();
    $active = monitoredTestApplication();
    monitoredTestApplication()->update(['external_check_enabled' => false]);
    monitoredTestApplication()->forceFill(['archived_at' => now()])->save();

    config(['monitoring.live_checks_enabled' => false]);
    $this->artisan('monitor:dispatch')->assertSuccessful();
    Queue::assertNothingPushed();

    config(['monitoring.live_checks_enabled' => true]);
    $this->artisan('monitor:dispatch')->assertSuccessful();
    Queue::assertPushed(CheckExternalApplication::class, 1);
    Queue::assertPushed(CheckExternalApplication::class, fn (CheckExternalApplication $job): bool => $job->applicationId === $active->id && $job->connection === 'database' && $job->slot % 300 === 0);
});

it('persists sanitized observations and confirms health, warning and recovery before data expires', function (): void {
    config(['monitoring.live_checks_enabled' => true]);
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'UTC'));
    $application = monitoredTestApplication();
    $expires = now()->addDays(45);
    $probe = Mockery::mock(ExternalProbe::class);
    $ok = new ProbeResult(CheckOutcome::Ok, 200, 70, $expires);
    $probe->shouldReceive('run')->times(6)->with($application->url, 200, null)->andReturn(
        $ok,
        $ok,
        new ProbeResult(CheckOutcome::Timeout),
        new ProbeResult(CheckOutcome::Slow, 200, 3100, $expires),
        $ok,
        $ok,
    );

    $status = app(ExternalCheckStatus::class);
    foreach (['unknown', 'healthy', 'unknown', 'warning', 'warning', 'healthy'] as $expected) {
        $job = new CheckExternalApplication($application->id, 1, now()->timestamp);
        $job->handle($probe);
        $job->handle($probe);

        expect($status->summarize($application->fresh('latestExternalObservation'))['status'])->toBe($expected);
        $this->travel(5)->minutes();
    }

    $this->assertDatabaseCount('external_observations', 6);
    expect($application->externalObservations()->where('http_status', 200)->first()?->tls_expires_at?->eq($expires))->toBeTrue();
    $this->travel(10)->minutes();

    expect($status->summarize($application->fresh('latestExternalObservation')))
        ->toMatchArray(['status' => 'unknown', 'coverage' => 'stale']);
});

it('skips disabled and archived checks and ignores results from superseded settings', function (): void {
    $application = monitoredTestApplication();
    $probe = Mockery::mock(ExternalProbe::class);
    $probe->shouldReceive('run')->once()->andReturnUsing(function () use ($application): ProbeResult {
        $application->forceFill(['external_check_generation' => 2])->save();

        return new ProbeResult(CheckOutcome::Ok, 200, 1);
    });

    $job = new CheckExternalApplication($application->id, 1, now()->timestamp);
    config(['monitoring.live_checks_enabled' => false]);
    $job->handle($probe);
    config(['monitoring.live_checks_enabled' => true]);
    $application->update(['external_check_enabled' => false]);
    $job->handle($probe);
    $application->update(['external_check_enabled' => true]);
    $application->forceFill(['archived_at' => now()])->save();
    $job->handle($probe);
    $application->forceFill(['archived_at' => null])->save();
    $job->handle($probe);
    $job->handle($probe);

    $this->assertDatabaseCount('external_observations', 0);
});

it('loads the current bearer token on the worker for the matching check configuration', function (): void {
    config(['monitoring.live_checks_enabled' => true]);
    $application = monitoredTestApplication();
    $token = 'test-bearer.worker';
    $application->forceFill(['external_bearer_token' => $token, 'external_check_generation' => 2])->save();
    $probe = Mockery::mock(ExternalProbe::class);
    $probe->shouldReceive('run')->once()->with($application->url, 200, $token)
        ->andReturn(new ProbeResult(CheckOutcome::Ok, 200, 90));

    (new CheckExternalApplication($application->id, 1, now()->timestamp))->handle($probe);
    $job = new CheckExternalApplication($application->id, 2, now()->timestamp);
    expect(serialize($job))->not->toContain($token);
    $job->handle($probe);
    $this->assertDatabaseCount('external_observations', 1);
    expect($application->externalObservations()->sole()->toJson())->not->toContain($token);
});

it('shows check history to the admin and keeps older evidence when settings change', function (): void {
    $application = monitoredTestApplication();
    $this->get("/applications/{$application->id}")->assertRedirect('/login');
    $admin = User::factory()->create(['admin_slot' => 1, 'auth_version' => 1, 'totp_secret' => 'test-enrollment']);
    $this->actingAs($admin)->withSession(['admin.version' => 1]);

    $application->externalObservations()->create([
        'generation' => 1,
        'scheduled_at' => now(),
        'checked_at' => now(),
        'outcome' => CheckOutcome::UnexpectedStatus,
        'http_status' => 302,
        'latency_ms' => 43,
        'streak' => 2,
        'confirmed_status' => 'warning',
    ]);

    $edit = ['name' => $application->name, 'environment' => $application->environment, 'url' => 'https://support.example.com/app'];
    $this->patch("/applications/{$application->id}", $edit + ['expected_http_status' => 99])
        ->assertRedirect('/applications')->assertSessionHasErrors('expected_http_status');
    $this->patch("/applications/{$application->id}", $edit + ['expected_http_status' => 301])
        ->assertRedirect('/applications');

    config(['monitoring.live_checks_enabled' => true]);
    $this->get("/applications/{$application->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->component('application-checks')
        ->where('application.expected_http_status', 301)
        ->where('application.monitor.status', 'unknown')
        ->where('application.monitor.coverage', 'awaiting')
        ->where('history.data.0.outcome', 'unexpected_status')
        ->where('history.data.0.http_status', 302)
        ->where('history.data.0.previous_settings', true));
});

it('prunes observations older than the approved retention window', function (): void {
    $application = monitoredTestApplication();
    foreach ([29, 31] as $days) {
        $application->externalObservations()->create([
            'generation' => 1,
            'scheduled_at' => now()->subDays($days),
            'checked_at' => now()->subDays($days),
            'outcome' => CheckOutcome::Ok,
            'streak' => 2,
            'confirmed_status' => 'healthy',
        ]);
    }

    $event = collect(app(Schedule::class)->events())->firstWhere('description', 'prune-external-observations');
    expect($event)->not->toBeNull();
    $event->run(app());

    expect(ExternalObservation::query()->sole()->checked_at->isAfter(now()->subDays(30)))->toBeTrue();
});
