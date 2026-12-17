<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

it('restricts the Herd local profile to direct loopback requests', function (): void {
    $this->app->instance('env', 'local');
    config(['app.local_loopback_only' => true]);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
        ->withHeader('X-Forwarded-For', '127.0.0.1')
        ->get('/login')->assertForbidden();
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get('/login')->assertOk();
});

function provisionAdmin(): void
{
    test()->artisan('admin:access', ['action' => 'create'])
        ->expectsQuestion('Admin phone number', '081234567890')
        ->expectsQuestion('New password', 'synthetic admin password')
        ->expectsQuestion('Confirm password', 'synthetic admin password')
        ->assertSuccessful();
}

function submitAdminPassword(): void
{
    test()->post('/login', ['phone' => '+6281234567890', 'password' => 'synthetic admin password'])
        ->assertRedirect('/two-factor');
}

/** @return array{code: string, recovery: string} */
function enrollAdminTotp(): array
{
    submitAdminPassword();
    test()->get('/')->assertRedirect('/login');
    test()->get('/two-factor')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('access')->where('mode', 'enroll')->missing('setupKey')->hasFlash('setupKey'));
    $secret = Crypt::decryptString(session('enrollment_key'));
    $code = app(Google2FA::class)->getCurrentOtp($secret);

    test()->post('/two-factor', ['method' => 'totp', 'code' => $code])->assertRedirect('/recovery-codes');
    $codes = Crypt::decrypt(session('new_codes'));
    test()->get('/recovery-codes')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('access')->where('mode', 'recovery-codes')->missing('recoveryCodes')->hasFlash('recoveryCodes', $codes));
    test()->get('/recovery-codes')->assertRedirect('/');
    test()->get('/')->assertOk();

    return ['code' => $code, 'recovery' => $codes[0]];
}

it('provisions one admin and requires TOTP enrollment before granting access', function (): void {
    $this->get('/')->assertRedirect('/login');
    $this->get('/register')->assertNotFound();
    $this->get('/two-factor')->assertRedirect('/login');
    provisionAdmin();
    $this->artisan('admin:access', ['action' => 'create'])
        ->expectsQuestion('Admin phone number', '+6281234567891')
        ->expectsQuestion('New password', 'a different synthetic password')
        ->expectsQuestion('Confirm password', 'a different synthetic password')
        ->assertFailed();

    $issued = enrollAdminTotp();
    $user = User::query()->sole();
    expect($user->recovery_hashes)->toContain(hash('sha256', $issued['recovery']))
        ->and($user->recovery_hashes)->not->toContain($issued['recovery'])
        ->and($user->getRawOriginal('totp_secret'))->not->toBe($user->totp_secret);
    $this->assertDatabaseHas('audit_events', ['event' => 'admin.totp_enrolled', 'user_id' => $user->id]);
    $this->post('/logout')->assertRedirect('/login');
    $this->get('/')->assertRedirect('/login');

    submitAdminPassword();
    $this->from('/two-factor')->post('/two-factor', ['method' => 'totp', 'code' => $issued['code']])
        ->assertSessionHasErrors('code');
    $this->post('/two-factor', ['method' => 'recovery', 'code' => $issued['recovery']])->assertRedirect('/');
    $this->post('/logout')->assertRedirect('/login');
    submitAdminPassword();
    $this->from('/two-factor')->post('/two-factor', ['method' => 'recovery', 'code' => $issued['recovery']])
        ->assertSessionHasErrors('code');
    expect(DB::table('audit_events')->where('event', 'login.recovery_used')->count())->toBe(1);
});

it('invalidates existing dashboard sessions when terminal recovery takes place', function (): void {
    provisionAdmin();
    enrollAdminTotp();
    $this->artisan('admin:access', ['action' => 'recover'])
        ->expectsConfirmation('Reset the password, two-factor enrollment and existing access?', 'yes')
        ->expectsQuestion('New password', 'a recovered synthetic password')
        ->expectsQuestion('Confirm password', 'a recovered synthetic password')
        ->assertSuccessful();
    Auth::forgetGuards();
    $this->get('/')->assertRedirect('/login');
    $this->assertGuest();
    $user = User::query()->sole();
    expect($user->totp_secret)->toBeNull()->and($user->recovery_hashes)->toBeNull();
    $this->post('/login', ['phone' => '+6281234567890', 'password' => 'a recovered synthetic password'])
        ->assertRedirect('/two-factor');
    $this->get('/two-factor')->assertInertia(fn (AssertableInertia $page) => $page->where('mode', 'enroll'));
});

it('keeps enrollment open after a rejected code without a referrer', function (): void {
    provisionAdmin();
    $this->get('/login')->assertOk();
    submitAdminPassword();
    $headers = ['X-Requested-With' => 'XMLHttpRequest'];
    $this->get('/two-factor', $headers)->assertOk();
    $secret = Crypt::decryptString(session('enrollment_key'));

    $this->withSession(['_previous' => ['url' => route('login')]])
        ->post('/two-factor', ['method' => 'totp', 'code' => 'abcdef'], $headers)
        ->assertRedirect('/two-factor')
        ->assertSessionHasErrors('code');
    $this->get('/two-factor', $headers)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('mode', 'enroll')->hasFlash('setupKey', $secret));

    $this->post('/two-factor', ['method' => 'totp'], $headers)
        ->assertRedirect('/two-factor')
        ->assertSessionHasErrors('code');
    $code = app(Google2FA::class)->getCurrentOtp($secret);
    $this->post('/two-factor', ['method' => 'totp', 'code' => $code], $headers)
        ->assertRedirect('/recovery-codes');
});

it('explains why a timed-out verification returns to sign-in', function (): void {
    provisionAdmin();
    submitAdminPassword();
    $this->travel(6)->minutes();

    $this->post('/two-factor', ['method' => 'totp', 'code' => '123456'])
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['phone' => 'Your verification session is no longer active. Sign in again.']);
});

it('throttles repeated password attempts', function (): void {
    for ($attempt = 0; $attempt < 8; $attempt++) {
        $this->from('/login')->post('/login', ['phone' => '+6281234567890', 'password' => 'invalid'])
            ->assertSessionHasErrors('phone');
    }

    $this->post('/login', ['phone' => '+6281234567890', 'password' => 'invalid'])->assertStatus(429);
});
