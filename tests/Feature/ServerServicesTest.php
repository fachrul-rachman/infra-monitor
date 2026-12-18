<?php

use App\Models\Application;
use App\Models\Server;
use App\Models\ServerComponent;
use App\Models\ServerComponentSample;
use App\Models\User;
use App\Monitoring\ServerHeartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

/** @return array{0: Server, 1: string} */
function serviceServer(): array
{
    $server = Server::query()->create(['name' => 'VPS Utama', 'environment' => 'Testing']);
    $token = bin2hex(random_bytes(32));
    $server->forceFill(['agent_token_hash' => hash('sha256', $token)])->save();

    return [$server, $token];
}

/** Sends one report with the given services, then moves a minute on. */
function serviceReport(string $token, ?array $services, int $status = 201): void
{
    $report = [
        'schema_version' => 1,
        'report_id' => (string) Str::uuid(),
        'observed_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'agent_version' => '0.2.0',
        'resources' => ['cpu' => 1000, 'memory' => 2000, 'disk' => 3000],
        'permission_denied' => [],
    ];
    test()->withToken($token)->postJson('/api/v1/server-reports', $services === null ? $report : $report + ['services' => $services])
        ->assertStatus($status);
    test()->travel(1)->minute();
}

function serviceAdmin(): void
{
    $admin = User::factory()->create(['admin_slot' => 1, 'auth_version' => 1, 'totp_secret' => 'test-enrollment']);
    test()->actingAs($admin)->withSession(['admin.version' => 1]);
}

it('lets the admin track, relabel, link and stop tracking a service, within limits', function (): void {
    [$server] = serviceServer();
    $this->post("/servers/{$server->id}/services", ['unit' => 'nginx.service'])->assertRedirect('/login');
    serviceAdmin();
    $application = Application::query()->create(['name' => 'Portal', 'environment' => 'Production', 'url' => 'https://portal.example.com']);
    $archived = Application::query()->create(['name' => 'Old', 'environment' => 'Production', 'url' => 'https://old.example.com']);
    $archived->forceFill(['archived_at' => now()])->save();
    $url = "/servers/{$server->id}/services";

    foreach (['nginx', 'nginx.service; rm -rf', '../x.service', str_repeat('a', 95).'.service', 'docker:', 'docker:-x', 'docker:a b', 'docker:../x', 'docker:'.str_repeat('a', 64)] as $bad) {
        $this->from('/servers/'.$server->id)->post($url, ['unit' => $bad])->assertSessionHasErrors('unit');
    }
    $this->from('/servers/'.$server->id)->post($url, ['unit' => 'nginx.service', 'application_id' => $archived->id])->assertSessionHasErrors('application_id');
    $this->post($url, ['unit' => 'nginx.service', 'label' => 'Web server', 'application_id' => $application->id])->assertRedirect("/servers/{$server->id}");
    $this->from('/servers/'.$server->id)->post($url, ['unit' => 'nginx.service'])->assertSessionHasErrors('unit');

    $component = ServerComponent::query()->sole();
    $this->patch("{$url}/{$component->id}", ['unit' => 'docker:web-1', 'label' => null, 'application_id' => null])->assertRedirect();
    expect($component->fresh()?->unit)->toBe('docker:web-1')->and($component->fresh()?->application_id)->toBeNull();

    for ($i = 1; $i < ServerComponent::MAX_PER_SERVER; $i++) {
        $this->post($url, ['unit' => "extra{$i}.service"])->assertRedirect();
    }
    $this->from('/servers/'.$server->id)->post($url, ['unit' => 'one-too-many.service'])->assertSessionHasErrors('unit');

    $other = Server::query()->create(['name' => 'Other', 'environment' => 'Testing']);
    $this->delete("/servers/{$other->id}/services/{$component->id}")->assertNotFound();
    $this->delete("{$url}/{$component->id}")->assertRedirect();
    expect(ServerComponent::query()->count())->toBe(ServerComponent::MAX_PER_SERVER - 1);
    $this->assertDatabaseHas('audit_events', ['event' => 'server.service_added', 'server_id' => $server->id]);
});

it('stores only registered services and works out CPU from the change between reports', function (): void {
    $this->freezeSecond();
    [$server, $token] = serviceServer();
    $server->components()->create(['unit' => 'nginx.service']);
    $server->components()->create(['unit' => 'worker.service']);
    $nginx = fn (?int $usec, ?int $memory) => ['name' => 'nginx.service', 'cpu_usec' => $usec, 'memory_bytes' => $memory];

    serviceReport($token, [$nginx(10_000_000, 500), ['name' => 'unregistered.service', 'cpu_usec' => 1, 'memory_bytes' => 1]]);
    serviceReport($token, [$nginx(40_000_000, 600)]);
    $samples = ServerComponentSample::query()->orderBy('observed_at')->get();
    expect($samples)->toHaveCount(2)
        ->and($samples[0]->cpu)->toBeNull()
        ->and($samples[1]->cpu)->toBe(5000)
        ->and($samples[1]->memory_bytes)->toBe(600);

    serviceReport($token, [$nginx(1_000, 700)]);
    expect(ServerComponentSample::query()->orderByDesc('observed_at')->first()?->cpu)->toBeNull();

    $this->travel(11)->minutes();
    serviceReport($token, [$nginx(9_000_000_000, 700)]);
    expect(ServerComponentSample::query()->orderByDesc('observed_at')->first()?->cpu)->toBeNull();

    serviceReport($token, [$nginx(null, null)]);
    serviceReport($token, null);
    expect(ServerComponentSample::query()->count())->toBe(5);
});

it('refuses malformed service lists but still accepts reports without them', function (): void {
    [, $token] = serviceServer();
    $good = ['name' => 'nginx.service', 'cpu_usec' => 1, 'memory_bytes' => 1];

    serviceReport($token, [$good, $good], 422);
    serviceReport($token, [['name' => 'nginx', 'cpu_usec' => 1, 'memory_bytes' => 1]], 422);
    serviceReport($token, [['name' => 'nginx.service', 'cpu_usec' => -1, 'memory_bytes' => 1]], 422);
    serviceReport($token, [['name' => 'nginx.service', 'cpu_usec' => '1', 'memory_bytes' => 1]], 422);
    serviceReport($token, [['name' => 'nginx.service', 'cpu_usec' => 1]], 422);
    serviceReport($token, [$good + ['command' => 'ps aux']], 422);
    serviceReport($token, array_map(static fn (int $i): array => ['name' => "s{$i}.service", 'cpu_usec' => 1, 'memory_bytes' => 1], range(1, 21)), 422);
    serviceReport($token, [], 201);
    serviceReport($token, null);
});

it('shows tracked services on the server and application pages and prunes old samples', function (): void {
    $this->freezeSecond();
    [$server, $token] = serviceServer();
    $application = Application::query()->create(['name' => 'Portal', 'environment' => 'Production', 'url' => 'https://portal.example.com', 'server_id' => $server->id]);
    $server->components()->create(['unit' => 'nginx.service', 'label' => 'Web', 'application_id' => $application->id]);
    $server->components()->create(['unit' => 'idle.service']);
    serviceReport($token, [['name' => 'nginx.service', 'cpu_usec' => 0, 'memory_bytes' => 2048]]);
    serviceReport($token, [['name' => 'nginx.service', 'cpu_usec' => 6_000_000, 'memory_bytes' => 4096]]);
    serviceAdmin();

    $this->get("/servers/{$server->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('services.0.unit', 'idle.service')->where('services.0.state', 'waiting')
        ->where('services.1.unit', 'nginx.service')->where('services.1.state', 'running')
        ->where('services.1.cpu', 1000)->where('services.1.memory_bytes', 4096)
        ->where('services.1.application.name', 'Portal')->has('applicationOptions', 1));
    $this->get("/applications/{$application->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('resources.0.unit', 'nginx.service')->where('resources.0.server', 'VPS Utama'));

    $this->travel(4)->minutes();
    $this->get("/servers/{$server->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('services.1.state', 'stale'));

    $this->travel(31)->days();
    ServerHeartbeat::pruneHistory();
    expect(ServerComponentSample::query()->count())->toBe(0);
});

it('replies to every accepted report with the names of the services the owner registered', function (): void {
    [$server, $token] = serviceServer();
    $report = [
        'schema_version' => 1, 'report_id' => (string) Str::uuid(), 'observed_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'agent_version' => '0.5.0', 'resources' => ['cpu' => 1000, 'memory' => 2000, 'disk' => 3000], 'permission_denied' => [],
    ];

    $this->withToken($token)->postJson('/api/v1/server-reports', $report)->assertCreated()->assertExactJson(['accepted' => true, 'services' => []]);

    $server->components()->create(['unit' => 'nginx.service']);
    $server->components()->create(['unit' => 'docker:web-1']);
    $other = Server::query()->create(['name' => 'Other', 'environment' => 'Testing']);
    $other->components()->create(['unit' => 'private.service']);

    $this->postJson('/api/v1/server-reports', $report)->assertOk()
        ->assertExactJson(['accepted' => true, 'services' => ['docker:web-1', 'nginx.service']]);
    $fresh = array_replace($report, ['report_id' => (string) Str::uuid(), 'observed_at' => now()->addSecond()->utc()->format('Y-m-d\TH:i:s\Z')]);
    $this->postJson('/api/v1/server-reports', $fresh)->assertCreated()
        ->assertExactJson(['accepted' => true, 'services' => ['docker:web-1', 'nginx.service']]);
});
