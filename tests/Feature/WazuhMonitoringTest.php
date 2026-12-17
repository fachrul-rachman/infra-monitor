<?php

use App\Jobs\DeliverDiscordNotifications;
use App\Models\Incident;
use App\Models\SecurityFinding;
use App\Models\Server;
use App\Models\User;
use App\Monitoring\DiscordWebhook;
use App\Monitoring\SecurityCoverage;
use App\Monitoring\WazuhIndexer;
use App\Monitoring\WazuhSync;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

function wazuhFixtureHit(string $event = 'fixture-event-001', string $agent = '007'): array
{
    return [
        '_source' => [
            '@timestamp' => '2026-12-16T09:51:00.123Z',
            'message' => 'synthetic-sensitive-marker',
            'wazuh' => [
                'agent' => ['id' => $agent],
                'event' => ['id' => $event],
                'rule' => ['id' => 'fixture.rule', 'level' => 'critical', 'title' => 'synthetic-sensitive-marker'],
            ],
        ],
        'sort' => [1797414660123, $event, 'fixture.rule'],
    ];
}

function wazuhFixturePage(array $hits, int $failed = 0): array
{
    return ['timed_out' => false, '_shards' => ['total' => 2, 'failed' => $failed], 'hits' => ['hits' => $hits]];
}

function mappedWazuhServer(): Server
{
    config(['wazuh.enabled' => true, 'wazuh.origin' => 'https://indexer.example:9200']);
    $server = Server::query()->create(['name' => 'Fixture server', 'environment' => 'Testing']);
    $server->wazuh_agent_id = '007';
    $server->wazuh_source_key = app(WazuhIndexer::class)->sourceKey();
    $server->wazuh_mapped_at = CarbonImmutable::parse('2026-12-16T09:50:00Z');
    $server->save();

    return $server;
}

function wazuhAdmin(): void
{
    $admin = User::factory()->create(['admin_slot' => 1, 'auth_version' => 1, 'totp_secret' => 'test-enrollment']);
    test()->actingAs($admin)->withSession(['admin.version' => 1]);
}

it('requires admin and leaves security not monitored until a source is configured', function (): void {
    $this->get('/security')->assertRedirect('/login');
    $this->patch('/security/servers/999999')->assertRedirect('/login');
    $this->post('/security/findings/999999/close')->assertRedirect('/login');
    wazuhAdmin();
    $this->get('/security')->assertInertia(fn (AssertableInertia $page) => $page->component('security')
        ->where('coverage.status', 'Not monitored')->has('findings.data', 0));
});

it('uniquely maps an agent through admin and can remove the mapping', function (): void {
    config(['wazuh.origin' => 'https://indexer.example:9200']);
    wazuhAdmin();
    $first = Server::query()->create(['name' => 'First fixture', 'environment' => 'Testing']);
    $second = Server::query()->create(['name' => 'Second fixture', 'environment' => 'Testing']);
    $this->patch("/security/servers/{$first->id}", ['agent_id' => '007'])->assertRedirect('/security');
    $this->from('/security')->patch("/security/servers/{$second->id}", ['agent_id' => '007'])
        ->assertSessionHasErrors('agent_id');
    expect($first->fresh()?->wazuh_agent_id)->toBe('007');
    $this->patch("/security/servers/{$first->id}", ['agent_id' => null])->assertRedirect('/security');
    expect($first->fresh()?->wazuh_agent_id)->toBeNull();
    $this->assertDatabaseHas('audit_events', ['event' => 'security.wazuh_mapping_updated', 'server_id' => $first->id]);
});

it('keeps attributable sanitized findings open during source failure and closes them only after review', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-16T09:55:00Z'));
    $server = mappedWazuhServer();
    $page = wazuhFixturePage([wazuhFixtureHit(), wazuhFixtureHit('fixture-event-002', '999')]);
    $indexer = Mockery::mock(WazuhIndexer::class)->makePartial();
    $indexer->shouldReceive('search')->withArgs(static function (array $query): bool {
        return $query['query']['bool']['filter'][0]['terms']['wazuh.agent.id'] === ['007']
            && ! in_array('message', $query['_source'], true)
            && ! in_array('wazuh.rule.title', $query['_source'], true);
    })->andReturn($page, null, $page);
    $this->app->instance(WazuhIndexer::class, $indexer);
    expect(app(WazuhSync::class)->run())->toBeTrue();
    $finding = SecurityFinding::query()->sole();
    expect($finding->server_id)->toBe($server->id)
        ->and($finding->severity)->toBe('critical')
        ->and(json_encode($finding))->not->toContain('synthetic-sensitive-marker');
    $incident = Incident::query()->sole();
    expect($incident->kind)->toBe('security_finding')->and($incident->server_id)->toBe($server->id)
        ->and($incident->severity)->toBe('critical')->and($incident->active_slot)->toBe(1)
        ->and(json_encode($incident->opening_evidence))->not->toContain('synthetic-sensitive-marker');

    $this->travel(5)->minutes();
    expect(app(WazuhSync::class)->run())->toBeFalse();
    expect(app(SecurityCoverage::class)->summary()['status'])->toBe('Unknown');
    wazuhAdmin();
    $this->get('/security')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('coverage.openCritical', 1)->where('findings.data.0.closedAt', null));

    $url = '/security/findings/'.$finding->id.'/close';
    $this->from('/security')->post($url, ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post($url, ['reason' => 'Reviewed fixture evidence.'])->assertRedirect('/security');
    expect(app(WazuhSync::class)->run())->toBeTrue();
    expect(SecurityFinding::query()->count())->toBe(1)
        ->and($finding->fresh()?->closure_reason)->toBe('Reviewed fixture evidence.')
        ->and($finding->fresh()?->closed_at)->not->toBeNull();
    $this->assertDatabaseHas('audit_events', ['event' => 'security.finding_closed', 'server_id' => $server->id]);
    expect($incident->fresh()?->active_slot)->toBeNull()->and($incident->fresh()?->resolved_at)->not->toBeNull()
        ->and(DB::table('discord_deliveries')->orderBy('id')->pluck('kind')->all())->toBe(['opened', 'resolved'])
        ->and(Incident::query()->count())->toBe(1);

    $newFinding = $finding->replicate(['closed_at', 'closed_by', 'closure_reason']);
    $newFinding->event_id = 'still-open-fixture';
    $newFinding->save();
    $this->travel(91)->days();
    SecurityFinding::pruneClosed();
    expect(SecurityFinding::query()->sole()->event_id)->toBe('still-open-fixture');
});

it('resumes a saved page after an incomplete indexer response', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-16T09:55:00Z'));
    mappedWazuhServer();
    $first = collect(range(1, 50))->map(fn ($number) => wazuhFixtureHit(sprintf('fixture-event-%03d', $number)))->all();
    $last = wazuhFixtureHit('fixture-event-051');
    $cursor = $first[49]['sort'];
    $indexer = Mockery::mock(WazuhIndexer::class)->makePartial();
    $indexer->shouldReceive('search')->once()->ordered()
        ->withArgs(fn (array $query) => ! isset($query['search_after']))
        ->andReturn(wazuhFixturePage($first));
    $indexer->shouldReceive('search')->twice()->ordered()
        ->withArgs(fn (array $query) => $query['search_after'] === $cursor)
        ->andReturn(wazuhFixturePage([], failed: 1), wazuhFixturePage([$last]));
    $this->app->instance(WazuhIndexer::class, $indexer);
    expect(app(WazuhSync::class)->run())->toBeFalse()
        ->and(SecurityFinding::query()->count())->toBe(50);
    $this->travel(5)->minutes();
    expect(app(WazuhSync::class)->run())->toBeTrue()
        ->and(SecurityFinding::query()->count())->toBe(51)
        ->and(app(SecurityCoverage::class)->summary()['status'])->toBe('Recent indexer sync');
    $this->travel(21)->minutes();
    expect(app(SecurityCoverage::class)->summary()['status'])->toBe('Unknown')
        ->and(app(SecurityCoverage::class)->summary()['openCritical'])->toBe(51);
});

it('does not open an incident for a finding below critical or for one seen again', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-16T09:55:00Z'));
    mappedWazuhServer();
    $low = wazuhFixtureHit('fixture-low');
    $low['_source']['wazuh']['rule']['level'] = 'high';
    $indexer = Mockery::mock(WazuhIndexer::class)->makePartial();
    $indexer->shouldReceive('search')->andReturn(
        wazuhFixturePage([$low, wazuhFixtureHit('fixture-crit')]),
        wazuhFixturePage([wazuhFixtureHit('fixture-crit')]),
    );
    $this->app->instance(WazuhIndexer::class, $indexer);
    expect(app(WazuhSync::class)->run())->toBeTrue();
    $this->travel(5)->minutes();
    expect(app(WazuhSync::class)->run())->toBeTrue();

    expect(SecurityFinding::query()->count())->toBe(2)->and(Incident::query()->count())->toBe(1);

    config(['monitoring.discord_enabled' => true,
        'monitoring.discord_webhook' => 'https://discord.com/api/webhooks/'.str_repeat('1', 18).'/'.str_repeat('x', 32)]);
    Http::fake();
    (new DeliverDiscordNotifications)->handle(app(DiscordWebhook::class));
    Http::assertSent(static fn ($request): bool => str_contains((string) $request['content'], 'Critical incident')
        && str_contains((string) $request['content'], 'Critical Wazuh finding, rule fixture.rule'));
});
