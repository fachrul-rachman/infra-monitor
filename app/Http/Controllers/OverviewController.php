<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\BackupDefinition;
use App\Models\BackupRun;
use App\Models\Server;
use App\Models\ServerComponent;
use App\Monitoring\AssetHealth;
use App\Monitoring\BackupSchedule;
use App\Monitoring\ExternalCheckStatus;
use App\Monitoring\Health;
use App\Monitoring\SecurityCoverage;
use App\Monitoring\ServerComponents;
use App\Monitoring\ServerResources;
use App\Monitoring\UsageCharts;
use App\Support\FoundationHealth;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class OverviewController extends Controller
{
    public function __invoke(
        Request $request,
        FoundationHealth $foundation,
        SecurityCoverage $security,
        ExternalCheckStatus $checks,
    ): Response {
        if ($request->session()->pull('admin.clear_history')) {
            Inertia::clearHistory();
        }

        $now = now()->toImmutable();
        $day = $now->subDay();
        $groups = ['applications' => [], 'servers' => [], 'backups' => []];

        $applications = Application::query()->whereNull('archived_at')
            ->with(['latestExternalObservation', 'activeIncident', 'components.latestSample'])->get();
        foreach ($applications as $application) {
            $monitor = $checks->summarize($application);
            $groups['applications'][] = [
                'kind' => 'application', 'id' => $application->id, 'name' => $application->name,
                'health' => Health::from($monitor['status']), 'detail' => ['monitor' => $monitor],
            ];
        }

        $servers = Server::query()->whereNull('archived_at')->with(['latestReport', 'activeHeartbeatIncident', 'activeIncidents'])->get();
        foreach ($servers as $server) {
            $groups['servers'][] = [
                'kind' => 'server', 'id' => $server->id, 'name' => $server->name,
                'health' => AssetHealth::server($server), 'detail' => ['label' => AssetHealth::serverStatus($server)],
            ];
        }

        $backups = BackupDefinition::query()->whereNull('archived_at')->get();
        foreach ($backups as $backup) {
            $status = AssetHealth::backupStatus($backup, $now);
            $groups['backups'][] = [
                'kind' => 'backup', 'id' => $backup->id, 'name' => $backup->name,
                'health' => AssetHealth::backup($status), 'detail' => ['label' => $status],
            ];
        }

        $byUrgency = static fn (array $a, array $b): int => [Health::from($a['health'])->urgency(), $a['name']]
            <=> [Health::from($b['health'])->urgency(), $b['name']];
        $cards = [
            'servers' => $servers->map(static fn (Server $server): array => [
                'id' => $server->id, 'name' => $server->name, 'environment' => $server->environment,
                'health' => AssetHealth::server($server)->value, 'status' => AssetHealth::serverStatus($server),
                'usage' => ServerResources::usage($server->latestReport),
                'series' => UsageCharts::server($server, $day),
            ])->all(),
            'applications' => $applications->map(static function (Application $application) use ($checks, $now, $day): array {
                $monitor = $checks->summarize($application);
                $last = $application->latestExternalObservation;
                $current = $last !== null && $last->generation === $application->external_check_generation;
                $running = $application->components->map(static fn (ServerComponent $component): array => ServerComponents::summary($component, $now))
                    ->where('state', 'running');
                $withCpu = $running->whereNotNull('cpu');

                return [
                    'id' => $application->id, 'name' => $application->name, 'environment' => $application->environment,
                    'health' => $monitor['status'], 'monitor' => $monitor,
                    'series' => UsageCharts::application($application, $day),
                    'latency_ms' => $current ? $last->latency_ms : null,
                    'http_status' => $current ? $last->http_status : null,
                    'usage' => $running->isEmpty() ? null : [
                        'cpu' => $withCpu->isEmpty() ? null : (int) $withCpu->sum('cpu'),
                        'memory_bytes' => (int) $running->sum('memory_bytes'),
                    ],
                ];
            })->all(),
            'backups' => $backups->map(static function (BackupDefinition $backup) use ($now): array {
                $status = AssetHealth::backupStatus($backup, $now);
                $run = $backup->runs()->whereNotNull('outcome')->orderByDesc('finished_at')->first();

                return [
                    'id' => $backup->id, 'name' => $backup->name, 'environment' => $backup->environment,
                    'health' => AssetHealth::backup($status)->value, 'status' => $status, 'timezone' => $backup->timezone,
                    'runs' => $backup->runs()->whereNotNull('outcome')->orderByDesc('finished_at')->limit(7)->get(['outcome', 'size_bytes'])
                        ->reverse()->values()->map(static fn (BackupRun $row): array => ['outcome' => $row->outcome, 'size_bytes' => $row->size_bytes])->all(),
                    'last' => $run === null ? null : [
                        'outcome' => $run->outcome, 'finished_at' => $run->finished_at?->toIso8601String(),
                        'size_bytes' => $run->size_bytes, 'manual' => $run->scheduled_for === null,
                    ],
                    'next_run' => $backup->token_hash === null ? null : BackupSchedule::nextAfter($backup, $now)->toIso8601String(),
                ];
            })->all(),
        ];
        foreach ($cards as &$group) {
            usort($group, $byUrgency);
        }
        unset($group);

        $zero = ['healthy' => 0, 'warning' => 0, 'critical' => 0, 'unknown' => 0];
        $counts = array_map(
            static fn (array $group): array => array_merge($zero, array_count_values(
                array_map(static fn (array $asset): string => $asset['health']->value, $group),
            )),
            $groups,
        );

        $attention = array_filter(
            array_merge(...array_values($groups)),
            static fn (array $asset): bool => $asset['health'] !== Health::Healthy,
        );
        usort($attention, static fn (array $a, array $b): int => [$a['health']->urgency(), $a['name']]
            <=> [$b['health']->urgency(), $b['name']]);

        return Inertia::render('overview', [
            'health' => $foundation->checks(),
            'security' => $security->summary(),
            'cards' => $cards,
            'limits' => collect(ServerResources::METRICS)->mapWithKeys(static fn (string $metric): array => [$metric => ServerResources::limits($metric)])->all(),
            'slowMs' => config()->integer('monitoring.slow_ms'),
            'counts' => $counts,
            'attention' => array_map(static fn (array $asset): array => [
                'kind' => $asset['kind'], 'id' => $asset['id'], 'name' => $asset['name'],
                'health' => $asset['health']->value, ...$asset['detail'],
            ], $attention),
            'generatedAt' => $now->toIso8601String(),
        ]);
    }
}
