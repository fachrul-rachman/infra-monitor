<?php

namespace App\Http\Controllers;

use App\Models\SecurityFinding;
use App\Models\Server;
use App\Monitoring\IncidentLifecycle;
use App\Monitoring\SecurityCoverage;
use App\Monitoring\WazuhIndexer;
use App\Support\AdminAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class SecurityController extends Controller
{
    public function index(SecurityCoverage $coverage, WazuhIndexer $indexer): Response
    {
        $source = $indexer->sourceKey();

        return Inertia::render('security', [
            'coverage' => $coverage->summary(),
            'mappingAvailable' => $source !== null,
            'servers' => Server::query()->whereNull('archived_at')->orderBy('name')->get()
                ->map(static fn (Server $server): array => [
                    'id' => $server->id,
                    'name' => $server->name,
                    'agentId' => $server->wazuh_source_key === $source ? $server->wazuh_agent_id : null,
                ]),
            'findings' => SecurityFinding::query()->with('server:id,name')
                ->orderByRaw('CASE WHEN closed_at IS NULL THEN 0 ELSE 1 END')
                ->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 WHEN 'low' THEN 3 ELSE 4 END")
                ->latest('observed_at')->latest('id')->simplePaginate(25)
                ->through(static fn (SecurityFinding $finding): array => [
                    'id' => $finding->id,
                    'server' => $finding->server?->name,
                    'agentId' => $finding->agent_id,
                    'eventId' => $finding->event_id,
                    'ruleId' => $finding->rule_id,
                    'severity' => $finding->severity,
                    'observedAt' => $finding->observed_at->toIso8601String(),
                    'closedAt' => $finding->closed_at?->toIso8601String(),
                    'closureReason' => $finding->closure_reason,
                ]),
        ]);
    }

    public function map(Request $request, Server $server, WazuhIndexer $indexer): RedirectResponse
    {
        $agent = $request->validate(['agent_id' => ['present', 'nullable', 'string', 'regex:/\A[0-9]{1,24}\z/']])['agent_id'];
        $source = $indexer->sourceKey();
        if ($agent !== null && $source === null) {
            throw ValidationException::withMessages(['agent_id' => 'Configure the Wazuh Indexer origin first.']);
        }

        try {
            DB::transaction(static function () use ($request, $server, $agent, $source): void {
                $current = Server::query()->lockForUpdate()->findOrFail($server->id);
                abort_if($current->archived_at !== null, 404);
                $current->wazuh_source_key = $agent === null ? null : $source;
                $current->wazuh_agent_id = $agent;
                if ($current->isDirty(['wazuh_source_key', 'wazuh_agent_id'])) {
                    $current->wazuh_mapped_at = $agent === null ? null : now();
                    $current->save();
                    AdminAccount::audit('security.wazuh_mapping_updated', $request->user(), serverId: $current->id);
                }
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['agent_id' => 'This agent is already linked to another server.']);
        }

        return redirect()->route('security.index');
    }

    public function close(Request $request, SecurityFinding $finding): RedirectResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];
        DB::transaction(static function () use ($request, $finding, $reason): void {
            $current = SecurityFinding::query()->lockForUpdate()->findOrFail($finding->id);
            if ($current->closed_at === null) {
                $current->update([
                    'closed_at' => now(),
                    'closed_by' => $request->user()?->id,
                    'closure_reason' => $reason,
                ]);
                $incident = IncidentLifecycle::active('security_finding:'.$current->id);
                if ($incident !== null) {
                    IncidentLifecycle::resolve($incident, ['source' => 'security_finding', 'rule_id' => $current->rule_id, 'finding_id' => $current->id], now()->toImmutable());
                }
                AdminAccount::audit('security.finding_closed', $request->user(), serverId: $current->server_id);
            }
        }, 3);

        return back();
    }
}
