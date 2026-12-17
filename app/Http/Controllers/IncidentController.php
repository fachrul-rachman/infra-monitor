<?php

namespace App\Http\Controllers;

use App\Models\DiscordDelivery;
use App\Models\Incident;
use App\Support\AdminAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class IncidentController extends Controller
{
    public function index(Request $request): Response
    {
        $applicationId = $request->integer('application');

        return Inertia::render('incidents', [
            'incidents' => Incident::query()->with(['application:id,name', 'server:id,name', 'backup:id,name', 'deliveries'])
                ->when($applicationId > 0, fn ($query) => $query->where('application_id', $applicationId))
                ->orderByRaw('CASE WHEN active_slot IS NULL THEN 1 ELSE 0 END')->latest('id')->paginate(25)->withQueryString(),
            'filtered' => $applicationId > 0,
            'discordEnabled' => config()->boolean('monitoring.discord_enabled'),
            'lastDiscordTest' => DiscordDelivery::query()->where('kind', 'test')->latest('id')
                ->first(['status', 'attempts', 'failure', 'sent_at']),
        ]);
    }

    public function show(Incident $incident): Response
    {
        return Inertia::render('incident', [
            'incident' => $incident->load(['application:id,name', 'server:id,name', 'deliveries']),
            'discordEnabled' => config()->boolean('monitoring.discord_enabled'),
        ]);
    }

    public function acknowledge(Request $request, Incident $incident): RedirectResponse
    {
        DB::transaction(static function () use ($request, $incident): void {
            $row = Incident::query()->lockForUpdate()->findOrFail($incident->id);
            if ($row->resolved_at === null && $row->acknowledged_at === null) {
                $row->update(['acknowledged_at' => now(), 'acknowledged_by' => $request->user()?->id]);
                AdminAccount::audit('incident.acknowledged', $request->user(), $row->application_id, $row->server_id);
            }
        });

        return redirect()->route('incidents.show', $incident);
    }
}
