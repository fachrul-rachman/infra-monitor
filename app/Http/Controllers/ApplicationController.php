<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\ApplicationHeartbeat;
use App\Models\ApplicationInternalCheck;
use App\Models\ExternalObservation;
use App\Models\Server;
use App\Models\ServerComponent;
use App\Monitoring\ExternalCheckStatus;
use App\Monitoring\IncidentLifecycle;
use App\Monitoring\MonitoredUrl;
use App\Monitoring\ServerComponents;
use App\Monitoring\TimeSeries;
use App\Support\AdminAccount;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class ApplicationController extends Controller
{
    public function index(ExternalCheckStatus $checks): Response
    {
        return Inertia::render('applications', [
            'applications' => Application::query()->with(['latestExternalObservation', 'activeIncident', 'server:id,name'])->latest('id')->get()
                ->map(fn (Application $application): array => $this->present($application, $checks)),
            'servers' => Server::query()->whereNull('archived_at')->orderBy('name')->get(['id', 'name']),
            'liveChecksEnabled' => config()->boolean('monitoring.live_checks_enabled'),
        ]);
    }

    public function show(Application $application, ExternalCheckStatus $checks): Response
    {
        $application->load(['latestExternalObservation', 'activeIncident', 'latestHeartbeat', 'latestInternalCheck', 'server:id,name']);
        $since = now()->subDays(config()->integer('monitoring.history_days'));
        $history = $application->externalObservations()->where('scheduled_at', '>=', $since)->latest('scheduled_at')->latest('id')->paginate(50)
            ->through(fn (ExternalObservation $observation): array => $checks->evidence($observation, $application->external_check_generation))
            ->withQueryString();
        $lastHeartbeat = $application->latestHeartbeat;
        $lastInternal = $application->latestInternalCheck;

        return Inertia::render('application-checks', [
            'application' => $this->present($application, $checks),
            'history' => $history,
            'historyDays' => config()->integer('monitoring.history_days'),
            'series' => $this->series($application, $since->toImmutable()),
            'slowMs' => config()->integer('monitoring.slow_ms'),
            'resources' => $application->components()->with(['latestSample', 'server:id,name'])->get()
                ->map(static fn (ServerComponent $component): array => [
                    ...ServerComponents::summary($component, now()->toImmutable()),
                    'server' => $component->server->name ?? '',
                ]),
            'intervalMinutes' => config()->integer('monitoring.interval_minutes'),
            'freshnessMinutes' => config()->integer('monitoring.freshness_minutes'),
            'heartbeat' => [
                'status' => match (true) {
                    $application->archived_at !== null => 'Archived',
                    $application->laravel_token_hash === null => 'Not configured',
                    $lastHeartbeat === null => 'Awaiting first report',
                    $lastHeartbeat->observed_at->lte(now()->subMinutes(ApplicationHeartbeat::FRESHNESS_MINUTES)) => 'Stale',
                    default => 'Reporting',
                },
                'history' => $application->heartbeats()->where('observed_at', '>=', $since)->latest('observed_at')->latest('id')
                    ->simplePaginate(25, ['*'], 'heartbeat_page')
                    ->through(static fn (ApplicationHeartbeat $report): array => [
                        'id' => $report->id,
                        'observed_at' => $report->observed_at->toIso8601String(),
                        'package_version' => $report->package_version,
                    ])->withQueryString(),
            ],
            'internalChecks' => [
                'status' => match (true) {
                    $application->archived_at !== null => 'Archived',
                    $application->laravel_token_hash === null => 'Not configured',
                    $lastInternal === null => 'No internal check report',
                    $lastInternal->observed_at->lte(now()->subMinutes(ApplicationInternalCheck::FRESHNESS_MINUTES)) => 'Stale',
                    default => 'Recent observation',
                },
                'history' => $application->internalChecks()->where('observed_at', '>=', $since)->latest('observed_at')->latest('id')
                    ->simplePaginate(25, ['*'], 'internal_page')
                    ->through(static fn (ApplicationInternalCheck $report): array => [
                        'id' => $report->id,
                        'observed_at' => $report->observed_at->toIso8601String(),
                        'database' => $report->database_status,
                        'storage' => $report->storage_status,
                    ])->withQueryString(),
            ],
        ]);
    }

    /**
     * Response time and worst status per 15 minutes, for the chart. Severity is 0 healthy, 1 unknown, 2 warning, 3 critical.
     *
     * @return array{since: int, until: int, bucket: int, points: list<array<string, int|null>>}
     */
    private function series(Application $application, CarbonImmutable $since): array
    {
        $severity = ['healthy' => 0, 'unknown' => 1, 'warning' => 2, 'critical' => 3];
        $rows = DB::table('external_observations')->where('application_id', $application->id)
            ->where('checked_at', '>=', $since)->orderBy('checked_at')->get(['checked_at', 'latency_ms', 'confirmed_status'])
            ->map(static fn (object $row): object => (object) [
                'checked_at' => $row->checked_at, 'latency_ms' => $row->latency_ms,
                'severity' => $severity[$row->confirmed_status] ?? 1,
            ]);

        return TimeSeries::chart($since, TimeSeries::maxPerBucket($rows, 'checked_at', ['latency_ms', 'severity']));
    }

    public function store(Request $request): RedirectResponse
    {
        $attributes = $this->validated($request);

        DB::transaction(static function () use ($attributes, $request): void {
            $application = Application::query()->create($attributes);
            AdminAccount::audit('application.registered', $request->user(), $application->id);
        });

        Inertia::flash('notice', 'Application registered.');

        return redirect()->route('applications.index');
    }

    public function update(Request $request, Application $application): RedirectResponse
    {
        $attributes = $this->validated($request, $application->id);

        DB::transaction(static function () use ($attributes, $request, $application): void {
            $current = Application::query()->lockForUpdate()->findOrFail($application->id);
            abort_if($current->archived_at !== null, 404);

            $current->fill($attributes);
            if ($current->isDirty()) {
                if ($current->isDirty(['url', 'expected_http_status', 'external_check_enabled'])) {
                    $current->external_check_generation++;
                }
                $current->save();
                AdminAccount::audit('application.updated', $request->user(), $current->id);
            }
        });

        Inertia::flash('notice', 'Application saved.');

        return redirect()->route('applications.index');
    }

    public function archive(Request $request, Application $application): RedirectResponse
    {
        DB::transaction(static function () use ($request, $application): void {
            $current = Application::query()->lockForUpdate()->findOrFail($application->id);
            if ($current->archived_at === null) {
                $current->archived_at = now();
                $current->laravel_token_hash = null;
                $current->save();
                IncidentLifecycle::closeForArchived('application_id', $current->id);
                AdminAccount::audit('application.archived', $request->user(), $current->id);
            }
        });

        Inertia::flash('notice', 'Application archived.');

        return redirect()->route('applications.index');
    }

    /** @return array<string, mixed> */
    private function present(Application $application, ExternalCheckStatus $checks): array
    {
        return [
            'id' => $application->id,
            'name' => $application->name,
            'environment' => $application->environment,
            'url' => $application->url,
            'archived_at' => $application->archived_at?->toIso8601String(),
            'expected_http_status' => $application->expected_http_status,
            'external_check_enabled' => $application->external_check_enabled,
            'server_id' => $application->server_id,
            'server' => $application->server?->only(['id', 'name']),
            'monitor' => $checks->summarize($application),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?int $ignoreId = null): array
    {
        $validator = Validator::make($request->only(['name', 'environment', 'url', 'external_check_enabled', 'expected_http_status', 'server_id']), [
            'name' => ['required', 'string', 'max:120'],
            'environment' => ['required', 'string', 'max:40'],
            'url' => [
                'required', 'string', 'max:2048',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || MonitoredUrl::parse($value) === null) {
                        $fail('Enter a public web address on the standard port, without a username or password.');
                    }
                },
                Rule::unique('applications', 'url')->whereNull('archived_at')->ignore($ignoreId),
            ],
            'external_check_enabled' => ['sometimes', 'required', 'boolean'],
            'expected_http_status' => ['sometimes', 'required', 'integer', 'between:200,599'],
            'server_id' => ['nullable', 'integer', Rule::exists('servers', 'id')->whereNull('archived_at')],
        ], [
            'url.unique' => 'This address is already registered.',
            'server_id.exists' => 'Choose a registered server.',
        ]);

        if ($validator->fails()) {
            throw (new ValidationException($validator))->redirectTo(route('applications.index'));
        }

        return $validator->validated();
    }
}
