<?php

use App\Models\Application;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

const PILOT_URL = 'https://support.example.com/app';

function signedInApplicationAdmin(): User
{
    $admin = User::factory()->create([
        'admin_slot' => 1,
        'auth_version' => 1,
        'totp_secret' => 'test-enrollment',
    ]);

    test()->actingAs($admin)->withSession(['admin.version' => 1]);

    return $admin;
}

it('requires an enrolled admin session to view or modify applications', function (): void {
    $application = Application::query()->create([
        'name' => 'Fixture',
        'environment' => 'Production',
        'url' => PILOT_URL,
    ]);

    $this->get('/applications')->assertRedirect('/login');
    $this->post('/applications')->assertRedirect('/login');
    $this->patch("/applications/{$application->id}")->assertRedirect('/login');
    $this->patch('/applications/999999')->assertRedirect('/login');
    $this->post("/applications/{$application->id}/archive")->assertRedirect('/login');
    $this->post('/applications/999999/archive')->assertRedirect('/login');

    $user = User::factory()->create(['auth_version' => 1]);
    $this->actingAs($user)->withSession(['admin.version' => 1])
        ->get('/applications')
        ->assertRedirect('/login');
});

it('registers and edits the approved target without making a request', function (): void {
    $admin = signedInApplicationAdmin();
    Http::fake();
    config(['monitoring.live_checks_enabled' => false]);

    $this->get('/applications')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('applications')
        ->has('applications', 0)
        ->has('servers', 0)
        ->where('liveChecksEnabled', false));

    $this->post('/applications', [
        'name' => 'Helpdesk Example',
        'environment' => 'Production',
        'url' => PILOT_URL,
    ])->assertRedirect('/applications');

    $application = Application::query()->sole();
    $this->get('/applications')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('applications', 1)->where('applications.0.url', PILOT_URL)
        ->where('applications.0.archived_at', null));
    $this->assertDatabaseHas('audit_events', [
        'event' => 'application.registered',
        'application_id' => $application->id,
        'user_id' => $admin->id,
    ]);

    $edited = ['name' => 'Example Helpdesk', 'environment' => 'Production', 'url' => PILOT_URL];
    $this->patch("/applications/{$application->id}", $edited)->assertRedirect('/applications');
    $this->patch("/applications/{$application->id}", $edited)->assertRedirect('/applications');
    $this->assertDatabaseHas('applications', array_merge($edited, ['id' => $application->id]));
    expect(DB::table('audit_events')->where('application_id', $application->id)
        ->where('event', 'application.updated')->count())->toBe(1);

    Http::assertNothingSent();
});

it('keeps the bearer token encrypted and lets the admin replace or remove it', function (): void {
    signedInApplicationAdmin();
    $base = ['name' => 'Protected fixture', 'environment' => 'Testing', 'url' => PILOT_URL];
    $token = '123|test-bearer.ABC_123~+/=';
    $this->post('/applications', $base + ['external_bearer_token' => $token])->assertRedirect('/applications');

    $application = Application::query()->sole();
    $path = "/applications/{$application->id}";
    expect($application->external_bearer_token)->toBe($token)
        ->and($application->getRawOriginal('external_bearer_token'))->not->toBe($token)
        ->and($application->toArray())->not->toHaveKey('external_bearer_token');
    foreach (['/applications' => 'applications.0', $path => 'application'] as $page => $prop) {
        $this->get($page)->assertDontSee($token)->assertInertia(fn (AssertableInertia $inertia) => $inertia
            ->where($prop.'.has_external_bearer_token', true)
            ->missing($prop.'.external_bearer_token'));
    }

    $this->patch($path, $base + ['external_bearer_token' => ''])->assertRedirect('/applications');
    expect($application->refresh()->external_bearer_token)->toBe($token)
        ->and($application->external_check_generation)->toBe(1);

    $replacement = 'test-bearer@fixture-123';
    $this->patch($path, $base + ['external_bearer_token' => $replacement])->assertRedirect('/applications');
    expect($application->refresh()->external_bearer_token)->toBe($replacement)
        ->and($application->external_check_generation)->toBe(2);

    $this->patch($path, $base + ['clear_external_bearer_token' => true])->assertRedirect('/applications');
    expect($application->refresh()->external_bearer_token)->toBeNull()
        ->and($application->external_check_generation)->toBe(3);

    $this->patch($path, $base + ['external_bearer_token' => $replacement])->assertRedirect('/applications');
    $changed = [...$base, 'url' => 'https://support.example.com/health'];
    $this->patch($path, $changed)->assertRedirect('/applications');
    expect($application->refresh()->external_bearer_token)->toBeNull()
        ->and($application->external_check_generation)->toBe(5);

    $this->patch($path, $changed + ['external_bearer_token' => $replacement])->assertRedirect('/applications');
    $this->post($path.'/archive')->assertRedirect('/applications');
    expect($application->refresh()->external_bearer_token)->toBeNull();
});

it('rejects bearer tokens for HTTP and invalid token values without flashing secrets', function (): void {
    signedInApplicationAdmin();
    $base = ['name' => 'Protected fixture', 'environment' => 'Testing', 'url' => PILOT_URL];
    foreach (['Bearer test-token', "test-token\r\nInjected: header", "test-token\n", "test\t-token", "test-token\u{200B}", str_repeat('a', 4097)] as $token) {
        $this->post('/applications', $base + ['external_bearer_token' => $token])
            ->assertSessionHasErrors('external_bearer_token')
            ->assertSessionMissing('_old_input.external_bearer_token');
    }

    $this->post('/applications', [...$base, 'url' => 'http://support.example.com/health', 'external_bearer_token' => 'test-token'])
        ->assertSessionHasErrors('external_bearer_token')
        ->assertSessionMissing('_old_input.external_bearer_token');
    $this->assertDatabaseCount('applications', 0);
});

it('rejects unsafe or duplicate addresses and unknown servers on registration and edit', function (): void {
    signedInApplicationAdmin();
    Http::fake();
    $base = ['name' => 'Helpdesk Example', 'environment' => 'Production', 'url' => PILOT_URL];
    $application = Application::query()->create($base);

    foreach (['http://127.0.0.1', 'https://localhost', 'https://example.com:8443/', 'https://user:pass@example.com/', 'ftp://example.com'] as $unsafe) {
        $payload = array_merge($base, ['url' => $unsafe]);
        $this->post('/applications', $payload)->assertRedirect('/applications')->assertSessionHasErrors('url');
        $this->patch("/applications/{$application->id}", $payload)
            ->assertRedirect('/applications')->assertSessionHasErrors('url');
    }

    $this->post('/applications', $base)->assertSessionHasErrors('url');

    $archivedServer = Server::query()->create(['name' => 'Old VPS', 'environment' => 'Production']);
    $archivedServer->forceFill(['archived_at' => now()])->save();
    foreach ([$archivedServer->id, 999999] as $serverId) {
        $this->post('/applications', array_merge($base, ['url' => 'https://other.example.org/', 'server_id' => $serverId]))
            ->assertSessionHasErrors('server_id');
    }

    $this->assertDatabaseCount('applications', 1);
    $this->assertDatabaseHas('applications', ['id' => $application->id, 'url' => PILOT_URL]);
    $this->assertDatabaseCount('audit_events', 0);
    Http::assertNothingSent();
});

it('registers any valid public address, links a server and frees the address after archiving', function (): void {
    signedInApplicationAdmin();
    Http::fake();
    $server = Server::query()->create(['name' => 'VPS Utama', 'environment' => 'Production']);
    $payload = ['name' => 'Portal', 'environment' => 'Production', 'url' => 'https://portal.example.org/login', 'server_id' => $server->id];

    $this->post('/applications', $payload)->assertRedirect('/applications')->assertSessionHasNoErrors();
    $application = Application::query()->sole();
    expect($application->server_id)->toBe($server->id);
    $this->get('/applications')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('applications.0.server.name', 'VPS Utama')->where('servers.0.name', 'VPS Utama'));
    $this->get("/servers/{$server->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->component('server')->where('applications.0.name', 'Portal'));

    $this->patch("/applications/{$application->id}", array_merge($payload, ['server_id' => null]))->assertSessionHasNoErrors();
    expect($application->fresh()?->server_id)->toBeNull();

    $this->post("/applications/{$application->id}/archive");
    $this->post('/applications', $payload)->assertSessionHasNoErrors();
    $this->assertDatabaseCount('applications', 2);
    Http::assertNothingSent();
});

it('archives a registration once, preserves its history, and prevents further edits', function (): void {
    $admin = signedInApplicationAdmin();
    Http::fake();
    $base = ['name' => 'Helpdesk Example', 'environment' => 'Production', 'url' => PILOT_URL];
    $this->post('/applications', $base)->assertRedirect('/applications');
    $application = Application::query()->sole();

    $this->post("/applications/{$application->id}/archive")->assertRedirect('/applications');
    $this->post("/applications/{$application->id}/archive")->assertRedirect('/applications');
    $this->patch("/applications/{$application->id}", array_merge($base, ['name' => 'Should not save']))
        ->assertNotFound();

    expect($application->fresh()?->archived_at)->not->toBeNull();
    $this->assertDatabaseHas('applications', ['id' => $application->id, 'name' => 'Helpdesk Example']);
    $this->assertDatabaseHas('audit_events', ['event' => 'application.archived', 'application_id' => $application->id, 'user_id' => $admin->id]);
    expect(DB::table('audit_events')->where('application_id', $application->id)->orderBy('id')->pluck('event')->all())
        ->toBe(['application.registered', 'application.archived']);
    Http::assertNothingSent();
});
