<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\BackupDefinition;
use App\Models\Server;
use App\Monitoring\AssetHealth;
use App\Monitoring\ExternalCheckStatus;
use App\Monitoring\Health;
use App\Monitoring\SecurityCoverage;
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
        $groups = ['applications' => [], 'servers' => [], 'backups' => []];

        $applications = Application::query()->whereNull('archived_at')
            ->with(['latestExternalObservation', 'activeIncident'])->get();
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

        foreach (BackupDefinition::query()->whereNull('archived_at')->get() as $backup) {
            $status = AssetHealth::backupStatus($backup, $now);
            $groups['backups'][] = [
                'kind' => 'backup', 'id' => $backup->id, 'name' => $backup->name,
                'health' => AssetHealth::backup($status), 'detail' => ['label' => $status],
            ];
        }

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
            'counts' => $counts,
            'attention' => array_map(static fn (array $asset): array => [
                'kind' => $asset['kind'], 'id' => $asset['id'], 'name' => $asset['name'],
                'health' => $asset['health']->value, ...$asset['detail'],
            ], $attention),
            'generatedAt' => $now->toIso8601String(),
        ]);
    }
}
