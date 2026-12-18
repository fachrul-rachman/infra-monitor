<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\Incident;
use App\Models\Server;
use App\Models\ServerComponent;
use App\Models\ServerReport;
use App\Monitoring\AssetHealth;
use App\Monitoring\ExternalCheckStatus;
use App\Monitoring\IncidentLifecycle;
use App\Monitoring\ServerComponents;
use App\Monitoring\ServerResources;
use App\Monitoring\TimeSeries;
use App\Support\AdminAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class ServerController extends Controller
{
    public function index(): Response
    {
        $servers = Server::query()->with(['latestReport', 'activeHeartbeatIncident', 'activeIncidents'])->latest('id')->simplePaginate(25)
            ->through(static function (Server $server): array {
                return [
                    'id' => $server->id,
                    'name' => $server->name,
                    'environment' => $server->environment,
                    'status' => AssetHealth::serverStatus($server),
                    'health' => AssetHealth::server($server)->value,
                    'last_report' => $server->latestReport?->observed_at->toIso8601String(),
                ];
            });

        return Inertia::render('servers', ['servers' => $servers]);
    }

    public function show(Server $server, ExternalCheckStatus $checks): Response
    {
        return Inertia::render('server', [
            'applications' => $server->applications()->whereNull('archived_at')
                ->with(['latestExternalObservation', 'activeIncident'])->orderBy('name')->get()
                ->map(static fn (Application $application): array => [
                    'id' => $application->id,
                    'name' => $application->name,
                    'environment' => $application->environment,
                    'monitor' => $checks->summarize($application),
                ]),
            'server' => [
                ...$server->only(['id', 'name', 'environment']),
                'status' => AssetHealth::serverStatus($server),
                'health' => AssetHealth::server($server)->value,
            ],
            'historyDays' => config()->integer('monitoring.history_days'),
            'reports' => $server->reports()->where('observed_at', '>=', now()->subDays(config()->integer('monitoring.history_days')))
                ->latest('observed_at')->latest('id')->paginate(50)->through(
                    static fn (ServerReport $report): array => [
                        'id' => $report->report_id,
                        'observed_at' => $report->observed_at->toIso8601String(),
                        'agent_version' => $report->agent_version,
                        'cpu' => $report->cpu,
                        'memory' => $report->memory,
                        'disk' => $report->disk,
                        'permission_denied' => $report->permission_denied,
                    ],
                ),
            'usage' => ServerResources::usage($server->latestReport()->first()),
            'series' => $this->series($server),
            'limits' => collect(ServerResources::METRICS)->mapWithKeys(static fn (string $metric): array => [$metric => ServerResources::limits($metric)])->all(),
            'services' => $server->components()->with(['latestSample', 'application:id,name'])->orderBy('unit')->get()
                ->map(static fn (ServerComponent $component): array => [
                    ...ServerComponents::summary($component, now()->toImmutable()),
                    'application' => $component->application?->only(['id', 'name']),
                ]),
            'applicationOptions' => Application::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name']),
            'incidents' => $server->incidents()->orderByRaw('CASE WHEN active_slot IS NULL THEN 1 ELSE 0 END')
                ->latest('opened_at')->limit(25)->get()->map(static fn (Incident $incident): array => [
                    'id' => $incident->id,
                    'kind' => $incident->kind,
                    'severity' => $incident->severity,
                    'metric' => $incident->latest_evidence['metric'] ?? null,
                    'opened_at' => $incident->opened_at->toIso8601String(),
                    'resolved_at' => $incident->resolved_at?->toIso8601String(),
                ]),
        ]);
    }

    /**
     * Three days of readings as 15-minute maximums, for the usage charts.
     *
     * @return array{since: int, until: int, bucket: int, points: list<array<string, int|null>>}
     */
    private function series(Server $server): array
    {
        $since = now()->subDays(config()->integer('monitoring.history_days'))->toImmutable();

        return TimeSeries::chart($since, TimeSeries::maxPerBucket(
            DB::table('server_reports')->where('server_id', $server->id)->where('observed_at', '>=', $since)
                ->orderBy('observed_at')->get(['observed_at', ...ServerResources::METRICS]),
            'observed_at',
            ServerResources::METRICS,
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $attributes = $this->validateServer($request);
        try {
            DB::transaction(static function () use ($request, $attributes): void {
                $server = Server::query()->create($attributes);
                AdminAccount::audit('server.registered', $request->user(), serverId: $server->id);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'This server name is already registered.']);
        }

        return redirect()->route('servers.index');
    }

    public function update(Request $request, Server $server): RedirectResponse
    {
        $attributes = $this->validateServer($request, $server);
        try {
            DB::transaction(static function () use ($request, $server, $attributes): void {
                $current = Server::query()->lockForUpdate()->findOrFail($server->id);
                abort_if($current->archived_at !== null, 404);
                if ($current->fill($attributes)->isDirty()) {
                    $current->save();
                    AdminAccount::audit('server.updated', $request->user(), serverId: $server->id);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'This server name is already registered.']);
        }

        return redirect()->route('servers.index');
    }

    public function archive(Request $request, Server $server): RedirectResponse
    {
        DB::transaction(static function () use ($request, $server): void {
            $current = Server::query()->lockForUpdate()->findOrFail($server->id);
            if ($current->archived_at === null) {
                $current->archived_at = now();
                $current->agent_token_hash = null;
                $current->wazuh_source_key = null;
                $current->wazuh_agent_id = null;
                $current->wazuh_mapped_at = null;
                $current->save();
                IncidentLifecycle::closeForArchived('server_id', $current->id);
                AdminAccount::audit('server.archived', $request->user(), serverId: $server->id);
            }
        });

        return redirect()->route('servers.index');
    }

    /** @return array<string, mixed> */
    private function validateServer(Request $request, ?Server $server = null): array
    {
        $name = Rule::unique('servers', 'name');

        return $request->validate([
            'name' => ['required', 'string', 'max:120', $server === null ? $name : $name->ignore($server->id)],
            'environment' => ['required', 'string', 'max:40'],
        ]);
    }
}
