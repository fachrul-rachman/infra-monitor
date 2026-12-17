<?php

use App\Models\Server;
use App\Models\User;
use App\Monitoring\ServerHeartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

const REPORT_PATH = '/api/v1/server-reports';

function serverReportFixture(array $overrides = []): array
{
    return array_replace([
        'schema_version' => 1,
        'report_id' => (string) Str::uuid(),
        'observed_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'agent_version' => '0.1.0',
        'resources' => ['cpu' => 230, 'memory' => 2300, 'disk' => null],
        'permission_denied' => ['disk'],
    ], $overrides);
}

function serverTokenFixture(Server $server): string
{
    $token = bin2hex(random_bytes(32));
    $server->agent_token_hash = hash('sha256', $token);
    $server->save();

    return $token;
}

it('restricts server management to an enrolled Admin and archives without deleting history', function (): void {
    $this->get('/servers')->assertRedirect('/login');
    $this->post('/servers')->assertRedirect('/login');
    $this->postJson(REPORT_PATH, serverReportFixture())->assertUnauthorized();
    $admin = User::factory()->create(['admin_slot' => 1, 'auth_version' => 1, 'totp_secret' => 'test-enrollment']);
    $this->actingAs($admin)->withSession(['admin.version' => 1]);
    $this->post('/servers', ['name' => 'Debian fixture', 'environment' => 'Testing'])->assertRedirect('/servers');
    $this->from('/servers')->post('/servers', ['name' => 'Debian fixture', 'environment' => 'Testing'])
        ->assertSessionHasErrors('name');
    $server = Server::query()->sole();
    $url = '/servers/'.$server->id;
    $this->get('/servers')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('servers')
        ->where('servers.data.0.status', 'Agent unconfigured')->missing('servers.data.0.agent_token_hash'));
    $this->patch($url, ['name' => 'Renamed server', 'environment' => 'Testing'])->assertRedirect('/servers');
    $token = serverTokenFixture($server);
    $this->withToken($token)->postJson(REPORT_PATH, serverReportFixture())->assertCreated();
    $this->post($url.'/archive')->assertRedirect('/servers');
    $this->postJson(REPORT_PATH, serverReportFixture())->assertUnauthorized();
    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->component('server')
        ->where('reports.data.0.permission_denied', ['disk']));
    expect($server->fresh()?->agent_token_hash)->toBeNull();
    $this->assertDatabaseHas('audit_events', ['event' => 'server.archived', 'server_id' => $server->id]);
});

it('scopes, validates, deduplicates, rotates and revokes agent reports', function (): void {
    $first = Server::query()->create(['name' => 'First', 'environment' => 'Testing']);
    $second = Server::query()->create(['name' => 'Second', 'environment' => 'Testing']);
    $token = serverTokenFixture($first);
    $otherToken = serverTokenFixture($second);
    $payload = serverReportFixture();

    $this->withToken($token)->postJson(REPORT_PATH, $payload + ['server_id' => $second->id])->assertUnprocessable();
    $this->postJson(REPORT_PATH, $payload)->assertCreated();
    $this->postJson(REPORT_PATH, $payload)->assertOk();
    $this->postJson(REPORT_PATH, array_replace($payload, ['agent_version' => '0.1.1']))->assertConflict();
    $this->postJson(REPORT_PATH, serverReportFixture(['resources' => ['cpu' => -1, 'memory' => '12', 'disk' => null]]))
        ->assertUnprocessable();
    $this->postJson(REPORT_PATH, serverReportFixture(['observed_at' => now()->addMinute()->utc()->format('Y-m-d\TH:i:s\Z')]))
        ->assertUnprocessable();
    $this->postJson(REPORT_PATH, $payload + ['oversized' => str_repeat('a', 8192)])->assertStatus(413);
    $this->withToken($otherToken)->postJson(REPORT_PATH, $payload)->assertCreated();
    expect($first->reports()->count())->toBe(1)->and($second->reports()->count())->toBe(1);

    $this->withoutMockingConsoleOutput();
    $this->artisan('monitor:server-token', ['server' => $first->id]);
    $replacement = trim(Artisan::output());
    expect(hash('sha256', $replacement))->toBe($first->fresh()?->agent_token_hash);
    $this->withToken($token)->postJson(REPORT_PATH, serverReportFixture())->assertUnauthorized();
    $this->withToken($replacement)->postJson(REPORT_PATH, serverReportFixture())->assertCreated();
    $this->artisan('monitor:server-token', ['server' => $first->id, '--revoke' => true]);
    $this->postJson(REPORT_PATH, serverReportFixture())->assertUnauthorized();
    $this->assertDatabaseHas('audit_events', ['event' => 'server.token.rotated', 'server_id' => $first->id]);
    $this->assertDatabaseHas('audit_events', ['event' => 'server.token.revoked', 'server_id' => $first->id]);
});

it('detects stale reports and requires two newer fresh reports to recover', function (): void {
    $this->freezeSecond();
    $server = Server::query()->create(['name' => 'Heartbeat', 'environment' => 'Testing']);
    $token = serverTokenFixture($server);
    $initial = serverReportFixture();
    ServerHeartbeat::evaluateMissingReports();
    expect($server->heartbeatIncidents()->count())->toBe(0);
    $this->withToken($token)->postJson(REPORT_PATH, $initial)->assertCreated();

    $this->travel(3)->minutes();
    ServerHeartbeat::evaluateMissingReports();
    ServerHeartbeat::evaluateMissingReports();
    expect($server->heartbeatIncidents()->count())->toBe(1);

    $olderAt = now()->subMinute()->utc()->format('Y-m-d\TH:i:s\Z');
    $this->postJson(REPORT_PATH, serverReportFixture(['observed_at' => $olderAt]))->assertCreated();
    $first = serverReportFixture();
    $this->postJson(REPORT_PATH, $first)->assertCreated();
    $this->postJson(REPORT_PATH, $first)->assertOk();
    expect($server->latestReport()->firstOrFail()->report_id)->toBe($first['report_id']);
    expect($server->activeHeartbeatIncident()->exists())->toBeTrue();
    $this->travel(1)->minute();
    $this->postJson(REPORT_PATH, serverReportFixture())->assertCreated();
    expect($server->activeHeartbeatIncident()->exists())->toBeFalse();
    expect($server->heartbeatIncidents()->sole()->resolved_at)->not->toBeNull();
    // Server incidents send the same opened and recovered notices as application incidents (RD4).
    expect(DB::table('discord_deliveries')->orderBy('id')->pluck('kind')->all())->toBe(['opened', 'resolved']);

    $this->travel(3)->minutes();
    ServerHeartbeat::evaluateMissingReports();
    $this->travel(31)->days();
    ServerHeartbeat::pruneHistory();
    expect($server->reports()->count())->toBe(0)
        ->and($server->heartbeatIncidents()->count())->toBe(1)
        ->and(ServerHeartbeat::coverage($server->refresh()))->toBe('Stale');
});
