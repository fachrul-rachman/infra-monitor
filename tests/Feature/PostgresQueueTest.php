<?php

use App\Models\Application;
use App\Monitoring\CheckOutcome;
use App\Monitoring\ExternalProbe;
use App\Monitoring\ProbeResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Fixtures\QueueProbe;

function requireIsolatedPostgresQueue(): void
{
    if (getenv('INFRA_POSTGRES_TEST') !== '1') {
        test()->markTestSkipped('Run with the isolated PostgreSQL integration environment.');
    }

    expect(DB::connection()->getDriverName())->toBe('pgsql')
        ->and(config('queue.default'))->toBe('database')
        ->and(DB::connection()->getDatabaseName())->toBe('infra_monitor_test');
}

it('persists, retries and fails real jobs through a separate database worker', function (): void {
    requireIsolatedPostgresQueue();
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $queue = 'foundation-test-'.bin2hex(random_bytes(6));
    $worker = static function () use ($queue): void {
        $process = new Process([
            PHP_BINARY, base_path('artisan'), 'queue:work', 'database',
            '--queue='.$queue, '--once', '--tries=2', '--sleep=0',
        ], base_path(), timeout: 30);
        $process->mustRun();
    };

    try {
        QueueProbe::dispatch($queue)->onQueue($queue);
        expect(DB::table('jobs')->where('queue', $queue)->count())->toBe(1);
        $worker();
        expect(Cache::store('database')->get($queue))->toBe(1)
            ->and(DB::table('jobs')->where('queue', $queue)->count())->toBe(1);
        $worker();
        expect(Cache::store('database')->get($queue))->toBe(2)
            ->and(DB::table('jobs')->where('queue', $queue)->count())->toBe(0);

        QueueProbe::dispatch($queue, true)->onQueue($queue);
        $worker();
        $worker();
        expect(DB::table('jobs')->where('queue', $queue)->count())->toBe(0)
            ->and(DB::table('failed_jobs')->where('queue', $queue)->count())->toBe(1);
    } finally {
        Cache::store('database')->forget($queue);
        DB::table('jobs')->where('queue', $queue)->delete();
        DB::table('failed_jobs')->where('queue', $queue)->delete();
    }
});

it('queues and persists an application check through the real PostgreSQL worker', function (): void {
    requireIsolatedPostgresQueue();
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    $application = Application::query()->create([
        'name' => 'Controlled queue check',
        'environment' => 'Testing',
        'url' => 'https://approved.example/health',
    ]);

    $probe = Mockery::mock(ExternalProbe::class);
    $probe->shouldReceive('run')->once()->with($application->url, 200, null)->andReturn(new ProbeResult(CheckOutcome::Ok, 200, 85));
    $this->app->instance(ExternalProbe::class, $probe);
    config(['monitoring.live_checks_enabled' => true]);

    $this->artisan('monitor:dispatch')->assertSuccessful();
    expect(DB::table('jobs')->count())->toBe(1);

    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertSuccessful();

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($application->externalObservations()->sole()->outcome)->toBe(CheckOutcome::Ok)
        ->and($application->externalObservations()->sole()->latency_ms)->toBe(85);
});
