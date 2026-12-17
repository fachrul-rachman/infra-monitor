<?php

use App\Models\Application;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

it('shares the number of active incidents with the signed in admin only', function (): void {
    $application = Application::query()->create([
        'name' => 'Fixture',
        'environment' => 'Testing',
        'url' => 'https://approved.example/health',
    ]);
    $incident = [
        'application_id' => $application->id,
        'kind' => 'external_http',
        'fingerprint' => 'external_http:application:'.$application->id,
        'severity' => 'critical',
        'opened_at' => now(),
        'last_observed_at' => now(),
        'opening_evidence' => [],
        'latest_evidence' => [],
    ];
    Incident::query()->create($incident + ['active_slot' => 1]);
    Incident::query()->create($incident + ['active_slot' => null, 'resolved_at' => now()]);

    $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->where('incidentCount', 0));

    $admin = User::factory()->create(['admin_slot' => 1, 'auth_version' => 1, 'totp_secret' => 'fixture']);
    $this->actingAs($admin)->withSession(['admin.version' => 1])
        ->get('/')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('overview')->where('incidentCount', 1));
});
