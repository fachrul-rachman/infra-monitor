<?php

use App\Jobs\DeliverDiscordNotifications;
use App\Models\BackupDefinition;
use App\Models\Incident;
use App\Models\User;
use App\Monitoring\BackupIncidents;
use App\Monitoring\BackupSchedule;
use App\Monitoring\DiscordWebhook;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

const BACKUP_EVENTS_PATH = '/api/v1/backup-events';

function backupFixture(string $name = 'Fixture backup'): array
{
    $backup = new BackupDefinition(['name' => $name, 'environment' => 'Testing', 'daily_time' => '09:00', 'timezone' => 'Asia/Jakarta']);
    BackupSchedule::restart($backup, now()->toImmutable());
    $token = bin2hex(random_bytes(32));
    $backup->token_hash = hash('sha256', $token);
    $backup->save();

    return [$backup, $token];
}

function backupEvent(string $kind, ?string $runId = null, ?string $slot = null): array
{
    return [
        'schema_version' => 1,
        'event_id' => (string) Str::uuid(),
        'run_id' => $runId ?? (string) Str::uuid(),
        'event_type' => $kind,
        'observed_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'scheduled_for' => $slot,
    ];
}

function backupAdmin(): void
{
    $admin = User::factory()->create(['admin_slot' => 1, 'auth_version' => 1, 'totp_secret' => 'test-enrollment']);
    test()->actingAs($admin)->withSession(['admin.version' => 1]);
}

it('registers and archives a backup and invalidates its scoped token', function (): void {
    $this->freezeSecond();
    $this->get('/backups')->assertRedirect('/login');
    $this->postJson(BACKUP_EVENTS_PATH, backupEvent('started'))->assertUnauthorized();
    backupAdmin();

    $details = ['name' => 'Herd fixture', 'environment' => 'Testing', 'daily_time' => '12:00', 'timezone' => 'Asia/Jakarta'];
    $this->from('/backups')->post('/backups', array_replace($details, ['timezone' => 'Unknown/Zone']))
        ->assertSessionHasErrors('timezone');
    $this->post('/backups', $details)->assertRedirect('/backups');
    $backup = BackupDefinition::query()->sole();
    $url = '/backups/'.$backup->id;
    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page
        ->component('backup')
        ->where('backup.status', 'Reporting not configured')->missing('backup.token_hash'));

    $this->withoutMockingConsoleOutput();
    expect($this->artisan('monitor:backup-token', ['backup' => $backup->id]))->toBe(0);
    $token = trim(Artisan::output());
    expect(hash('sha256', $token))->toBe($backup->fresh()?->token_hash);
    $this->withToken($token)->postJson(BACKUP_EVENTS_PATH, backupEvent('succeeded'))->assertCreated();
    expect($this->artisan('monitor:backup-token', ['backup' => $backup->id]))->toBe(0);
    $replacement = trim(Artisan::output());
    $this->postJson(BACKUP_EVENTS_PATH, backupEvent('started'))->assertUnauthorized();
    $this->withToken($replacement)->postJson(BACKUP_EVENTS_PATH, backupEvent('succeeded'))->assertCreated();
    $this->post($url.'/archive')->assertRedirect('/backups');
    $this->postJson(BACKUP_EVENTS_PATH, backupEvent('started'))->assertUnauthorized();
    $this->assertDatabaseHas('audit_events', ['event' => 'backup.archived', 'backup_definition_id' => $backup->id]);
    expect($backup->runs()->count())->toBe(2);
});

it('deduplicates scoped events, accepts terminal-first reporting and rejects conflicting outcomes', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-16T01:50:00Z'));
    [$backup, $token] = backupFixture();
    [$other, $otherToken] = backupFixture('Other fixture');
    $slot = '2026-12-16T02:00:00Z';
    $this->travelTo(CarbonImmutable::parse('2026-12-16T02:10:00Z'));
    $terminal = backupEvent('succeeded', slot: $slot);

    $this->withToken($token)->postJson(BACKUP_EVENTS_PATH, $terminal + ['backup_id' => $other->id])->assertUnprocessable();
    $this->postJson(BACKUP_EVENTS_PATH, $terminal + ['raw_log' => 'synthetic-secret-marker'])->assertUnprocessable();
    $this->postJson(BACKUP_EVENTS_PATH, $terminal)->assertCreated();
    $this->postJson(BACKUP_EVENTS_PATH, $terminal)->assertOk();
    $this->postJson(BACKUP_EVENTS_PATH, array_replace($terminal, ['event_type' => 'failed']))->assertConflict();
    $this->postJson(BACKUP_EVENTS_PATH, backupEvent('failed', $terminal['run_id'], $slot))->assertConflict();
    $this->postJson(BACKUP_EVENTS_PATH, backupEvent('started', slot: $slot))->assertConflict();

    $start = array_replace(backupEvent('started', $terminal['run_id'], $slot), ['observed_at' => '2026-12-16T02:02:00Z']);
    $this->postJson(BACKUP_EVENTS_PATH, $start)->assertCreated();
    $this->withToken($otherToken)->postJson(BACKUP_EVENTS_PATH, $terminal)->assertCreated();
    expect($backup->runs()->sole()->outcome)->toBe('succeeded')
        ->and($backup->runs()->sole()->started_at?->toIso8601String())->toBe('2026-12-16T02:02:00+00:00')
        ->and($backup->events()->count())->toBe(2)
        ->and($other->events()->count())->toBe(1);
    $this->assertDatabaseCount('discord_deliveries', 0);
});

it('preserves missed windows through manual success and distinguishes overdue and failed scheduled runs', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-16T01:50:00Z'));
    [$backup, $token] = backupFixture();
    $this->travelTo(CarbonImmutable::parse('2026-12-16T02:30:00Z'));
    $this->withToken($token)->postJson(BACKUP_EVENTS_PATH, backupEvent('succeeded'))->assertCreated();
    BackupSchedule::recordMissedWindows();
    BackupSchedule::recordMissedWindows();
    expect($backup->runs()->whereNotNull('missed_at')->count())->toBe(1);
    backupAdmin();
    $url = '/backups/'.$backup->id;
    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->where('backup.status', 'Missed report'));

    $start = backupEvent('started', slot: '2026-12-16T02:00:00Z');
    $this->postJson(BACKUP_EVENTS_PATH, $start)->assertCreated();
    $this->travel(2)->hours();
    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->where('backup.status', 'Overdue'));
    $this->postJson(BACKUP_EVENTS_PATH, backupEvent('failed', $start['run_id'], $start['scheduled_for']))->assertCreated();
    $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->where('backup.status', 'Failed'));
    $late = $backup->runs()->where('run_id', $start['run_id'])->firstOrFail();
    expect($late->missed_at)->not->toBeNull()->and($late->finished_received_at)->not->toBeNull();

    $this->travel(31)->days();
    BackupSchedule::pruneHistory();
    expect($backup->runs()->count())->toBe(0)->and($backup->events()->count())->toBe(0);
});

it('converts the daily schedule in its own timezone across a daylight saving change', function (): void {
    $backup = new BackupDefinition(['daily_time' => '09:00', 'timezone' => 'America/New_York']);
    expect(BackupSchedule::nextAfter($backup, CarbonImmutable::parse('2026-03-07T14:00:00Z'))->toIso8601String())
        ->toBe('2026-03-08T13:00:00+00:00');
});

function backupIncidents(BackupDefinition $backup): array
{
    return Incident::query()->where('backup_definition_id', $backup->id)->orderBy('id')
        ->get()->map(static fn (Incident $incident): string => $incident->kind.':'.$incident->severity.':'.($incident->active_slot === 1 ? 'open' : 'resolved'))->all();
}

it('opens one incident for a failed, missed or overdue scheduled run and resolves it on the next scheduled success', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-16T01:50:00Z'));
    [$backup, $token] = backupFixture();

    $this->travelTo(CarbonImmutable::parse('2026-12-16T02:10:00Z'));
    $failed = backupEvent('failed', slot: '2026-12-16T02:00:00Z');
    $this->withToken($token)->postJson(BACKUP_EVENTS_PATH, $failed)->assertCreated();
    BackupIncidents::sweep();
    expect(backupIncidents($backup))->toBe(['backup_run:critical:open']);

    $this->travelTo(CarbonImmutable::parse('2026-12-17T02:40:00Z'));
    BackupSchedule::recordMissedWindows();
    BackupIncidents::sweep();
    BackupIncidents::sweep();
    expect(backupIncidents($backup))->toBe(['backup_run:critical:open'])
        ->and(Incident::query()->sole()->latest_evidence['status'])->toBe('Missed report');

    $this->travelTo(CarbonImmutable::parse('2026-12-18T02:05:00Z'));
    $this->postJson(BACKUP_EVENTS_PATH, backupEvent('started', slot: '2026-12-18T02:00:00Z'))->assertCreated();
    $this->travelTo(CarbonImmutable::parse('2026-12-18T04:06:00Z'));
    BackupIncidents::sweep();
    expect(Incident::query()->sole()->latest_evidence['status'])->toBe('Overdue');

    $this->travelTo(CarbonImmutable::parse('2026-12-19T02:10:00Z'));
    $this->postJson(BACKUP_EVENTS_PATH, backupEvent('succeeded', slot: '2026-12-19T02:00:00Z'))->assertCreated();
    expect(backupIncidents($backup))->toBe(['backup_run:critical:resolved'])
        ->and(DB::table('discord_deliveries')->orderBy('id')->pluck('kind')->all())->toBe(['opened', 'resolved']);
});

it('opens a Warning for a missed window by itself and keeps a running backup untouched', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-16T01:50:00Z'));
    [$backup] = backupFixture();

    $this->travelTo(CarbonImmutable::parse('2026-12-16T02:20:00Z'));
    BackupSchedule::recordMissedWindows();
    BackupIncidents::sweep();
    expect(backupIncidents($backup))->toBe([]);

    $this->travelTo(CarbonImmutable::parse('2026-12-16T02:31:00Z'));
    BackupSchedule::recordMissedWindows();
    BackupIncidents::sweep();
    expect(backupIncidents($backup))->toBe(['backup_run:warning:open']);
});

it('rolls a size that is zero or under half the usual into a Warning and clears it on a normal size', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-16T01:50:00Z'));
    [$backup, $token] = backupFixture();
    $send = function (?int $size, string $kind = 'succeeded') use ($token): void {
        $this->travel(1)->minutes();
        $event = backupEvent($kind);
        $this->withToken($token)->postJson(BACKUP_EVENTS_PATH, $size === null ? $event : $event + ['size_bytes' => $size])->assertCreated();
    };

    $send(1000);
    $send(1100);
    $send(300);
    expect(backupIncidents($backup))->toBe([]);

    $send(900);
    $send(null);
    $send(400);
    expect(backupIncidents($backup))->toBe(['backup_size:warning:open']);
    $send(null);
    expect(backupIncidents($backup))->toBe(['backup_size:warning:open']);
    $send(1000);
    expect(backupIncidents($backup))->toBe(['backup_size:warning:resolved']);
    $send(0);
    expect(backupIncidents($backup))->toBe(['backup_size:warning:resolved', 'backup_size:warning:open']);
});

it('accepts a size only on a succeeded event and shows an unusually small backup as a Warning', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-16T01:50:00Z'));
    [$backup, $token] = backupFixture();
    $this->travelTo(CarbonImmutable::parse('2026-12-16T02:10:00Z'));
    $slot = '2026-12-16T02:00:00Z';

    $this->withToken($token)->postJson(BACKUP_EVENTS_PATH, backupEvent('started', slot: $slot) + ['size_bytes' => 5])->assertUnprocessable();
    $this->postJson(BACKUP_EVENTS_PATH, backupEvent('failed', slot: $slot) + ['size_bytes' => 5])->assertUnprocessable();
    $this->postJson(BACKUP_EVENTS_PATH, backupEvent('succeeded', slot: $slot) + ['size_bytes' => -1])->assertUnprocessable();
    $this->postJson(BACKUP_EVENTS_PATH, backupEvent('succeeded', slot: $slot) + ['size_bytes' => '10'])->assertUnprocessable();
    $this->postJson(BACKUP_EVENTS_PATH, backupEvent('succeeded', slot: $slot) + ['size_bytes' => 0])->assertCreated();
    expect($backup->runs()->sole()->size_bytes)->toBe(0)
        ->and(backupIncidents($backup))->toBe(['backup_size:warning:open']);

    backupAdmin();
    $this->get('/backups/'.$backup->id)->assertInertia(fn (AssertableInertia $page) => $page
        ->where('backup.status', 'Unusually small')->where('backup.health', 'warning')
        ->where('history.data.0.size_bytes', 0));
});

it('names the backup, not its free text, in the Discord notice', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-16T01:50:00Z'));
    [$backup, $token] = backupFixture('Nightly <@everyone> dump');
    $this->travelTo(CarbonImmutable::parse('2026-12-16T02:10:00Z'));
    $this->withToken($token)->postJson(BACKUP_EVENTS_PATH, backupEvent('failed', slot: '2026-12-16T02:00:00Z'))->assertCreated();

    config(['monitoring.discord_enabled' => true,
        'monitoring.discord_webhook' => 'https://discord.com/api/webhooks/'.str_repeat('1', 18).'/'.str_repeat('x', 32)]);
    Http::fake();
    (new DeliverDiscordNotifications)->handle(app(DiscordWebhook::class));
    Http::assertSent(static fn ($request): bool => str_contains((string) $request['content'], 'Backup Nightly everyone dump')
        && str_contains((string) $request['content'], 'Scheduled backup failed')
        && ! str_contains((string) $request['content'], '<@'));
});
