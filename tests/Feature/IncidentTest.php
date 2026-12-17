<?php

use App\Jobs\DeliverDiscordNotifications;
use App\Models\Application;
use App\Models\DiscordDelivery;
use App\Models\ExternalObservation;
use App\Models\Incident;
use App\Models\User;
use App\Monitoring\CheckOutcome;
use App\Monitoring\DiscordWebhook;
use App\Monitoring\EvaluateIncident;
use App\Monitoring\ExternalCheckStatus;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

function incidentApplication(): Application
{
    return Application::query()->create([
        'name' => 'Fixture @everyone',
        'environment' => 'Testing',
        'url' => 'https://approved.example/health',
    ])->refresh();
}

function recordIncidentResult(Application $application, CheckOutcome $outcome, int $streak, ?ExternalObservation $previous = null): ExternalObservation
{
    $record = $application->externalObservations()->create([
        'generation' => 1, 'scheduled_at' => now(), 'checked_at' => now(), 'outcome' => $outcome,
        'streak' => $streak, 'confirmed_status' => $streak >= 2 ? $outcome->candidateStatus() : 'unknown',
    ]);
    app(EvaluateIncident::class)->record($record, $previous);
    test()->travel(5)->minutes();

    return $record;
}

function fixtureDiscord(): string
{
    $webhook = 'https://discord.com/api/webhooks/'.str_repeat('1', 18).'/'.str_repeat('x', 32);
    config(['monitoring.discord_enabled' => true, 'monitoring.discord_webhook' => $webhook]);
    Http::preventStrayRequests();

    return $webhook.'?wait=true';
}

function deliverTestNotifications(): void
{
    (new DeliverDiscordNotifications)->handle(app(DiscordWebhook::class));
}

it('opens, escalates, acknowledges, resolves and records recurrence without duplicating alerts', function (): void {
    $application = incidentApplication();
    $first = recordIncidentResult($application, CheckOutcome::Slow, 1);
    $this->assertDatabaseCount('incidents', 0);
    recordIncidentResult($application, CheckOutcome::Slow, 2, $first);
    $incident = Incident::query()->sole();
    expect($incident->severity)->toBe('warning');

    $first = recordIncidentResult($application, CheckOutcome::Timeout, 2, $first);
    recordIncidentResult($application, CheckOutcome::ConnectionFailure, 2, $first);
    expect($incident->fresh()->severity)->toBe('critical');
    expect(app(ExternalCheckStatus::class)->summarize($application->fresh())['status'])->toBe('critical');
    $this->get("/incidents/{$incident->id}")->assertRedirect('/login');

    $admin = User::factory()->create(['admin_slot' => 1, 'auth_version' => 1, 'totp_secret' => 'fixture']);
    $this->actingAs($admin)->withSession(['admin.version' => 1]);
    $this->post("/incidents/{$incident->id}/acknowledge")->assertRedirect("/incidents/{$incident->id}");
    $this->post("/incidents/{$incident->id}/acknowledge")->assertRedirect("/incidents/{$incident->id}");
    $this->assertDatabaseCount('audit_events', 1);
    $this->get("/incidents/{$incident->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->component('incident')->where('incident.severity', 'critical')->has('incident.deliveries', 1));
    $this->get("/incidents?application={$application->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->component('incidents')->where('filtered', true)->has('incidents.data', 1));
    $this->get('/incidents?application=999999')->assertInertia(fn (AssertableInertia $page) => $page->has('incidents.data', 0));

    $first = recordIncidentResult($application, CheckOutcome::Ok, 1);
    expect($incident->fresh()->resolved_at)->toBeNull();
    recordIncidentResult($application, CheckOutcome::Ok, 2, $first);
    expect($incident->fresh()->resolved_at)->not->toBeNull();

    $first = recordIncidentResult($application, CheckOutcome::Timeout, 1);
    recordIncidentResult($application, CheckOutcome::Timeout, 2, $first);
    $this->assertDatabaseCount('incidents', 2);
    $this->assertDatabaseCount('discord_deliveries', 3);
});

it('honors Discord rate limits and sends recovery only after a successful opening', function (): void {
    $application = incidentApplication();
    $first = recordIncidentResult($application, CheckOutcome::Timeout, 1);
    recordIncidentResult($application, CheckOutcome::Timeout, 2, $first);
    $url = fixtureDiscord();
    Http::fake([$url => Http::sequence()->push(['retry_after' => 70], 429)->push([], 200)->push([], 200)]);

    deliverTestNotifications();
    $opening = DiscordDelivery::query()->where('kind', 'opened')->sole();
    expect($opening->attempts)->toBe(1)->and($opening->status)->toBe('pending');
    deliverTestNotifications();
    Http::assertSentCount(1);

    $first = recordIncidentResult($application, CheckOutcome::Ok, 1);
    recordIncidentResult($application, CheckOutcome::Ok, 2, $first);
    deliverTestNotifications();
    expect($opening->fresh()->status)->toBe('sent');
    expect(DiscordDelivery::query()->where('kind', 'resolved')->sole()->status)->toBe('sent');
    Http::assertSentCount(3);
    $requests = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->all();
    expect($requests[0]['allowed_mentions'])->toBe(['parse' => []])
        ->and($requests[1]['content'])->not->toContain('@everyone')
        ->and($requests[2]['content'])->toContain('Recovered');
});

it('pauses sends, caps retries and exposes terminal failure', function (): void {
    DiscordDelivery::enqueue('test');
    $url = fixtureDiscord();
    Http::fake([$url => Http::sequence()->push([], 503)->push([], 503)->push([], 503)]);
    config(['monitoring.discord_enabled' => false]);
    deliverTestNotifications();
    Http::assertNothingSent();
    config(['monitoring.discord_enabled' => true]);

    for ($attempt = 0; $attempt < 4; $attempt++) {
        deliverTestNotifications();
        $this->travel(5)->minutes();
    }
    expect(DiscordDelivery::query()->sole()->status)->toBe('failed');
    Http::assertSentCount(3);
});

it('skips both messages when the incident recovers before any opening attempt', function (): void {
    $application = incidentApplication();
    $first = recordIncidentResult($application, CheckOutcome::Slow, 1);
    recordIncidentResult($application, CheckOutcome::Slow, 2, $first);
    $first = recordIncidentResult($application, CheckOutcome::Ok, 1);
    recordIncidentResult($application, CheckOutcome::Ok, 2, $first);
    fixtureDiscord();
    Http::fake();
    deliverTestNotifications();
    expect(DiscordDelivery::query()->pluck('status')->all())->toBe(['skipped', 'skipped']);
    Http::assertNothingSent();
});

it('prunes closed history after 90 days and keeps open incidents', function (): void {
    $application = incidentApplication();
    $first = recordIncidentResult($application, CheckOutcome::Slow, 1);
    recordIncidentResult($application, CheckOutcome::Slow, 2, $first);
    $first = recordIncidentResult($application, CheckOutcome::Ok, 1);
    recordIncidentResult($application, CheckOutcome::Ok, 2, $first);
    $first = recordIncidentResult($application, CheckOutcome::Timeout, 1);
    recordIncidentResult($application, CheckOutcome::Timeout, 2, $first);
    $this->travel(91)->days();

    $event = collect(app(Schedule::class)->events())->firstWhere('description', 'prune-incident-history');
    expect($event)->not->toBeNull();
    $event->run(app());
    expect(Incident::query()->sole()->resolved_at)->toBeNull();
    expect(DiscordDelivery::query()->sole()->kind)->toBe('opened');
});
