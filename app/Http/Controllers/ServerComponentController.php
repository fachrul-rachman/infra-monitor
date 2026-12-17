<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\ServerComponent;
use App\Support\AdminAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The owner chooses which services of a server are tracked, by the same name the agent is told to report. */
final class ServerComponentController extends Controller
{
    public function store(Request $request, Server $server): RedirectResponse
    {
        $attributes = $this->validated($request);
        try {
            DB::transaction(static function () use ($request, $server, $attributes): void {
                $current = Server::query()->lockForUpdate()->findOrFail($server->id);
                abort_if($current->archived_at !== null, 404);
                if ($current->components()->count() >= ServerComponent::MAX_PER_SERVER) {
                    throw ValidationException::withMessages(['unit' => 'A server can track at most '.ServerComponent::MAX_PER_SERVER.' services.']);
                }
                $current->components()->create($attributes);
                AdminAccount::audit('server.service_added', $request->user(), serverId: $current->id);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['unit' => 'This service is already tracked on this server.']);
        }

        return redirect()->route('servers.show', $server);
    }

    public function update(Request $request, Server $server, ServerComponent $component): RedirectResponse
    {
        abort_unless($component->server_id === $server->id, 404);
        $attributes = $this->validated($request);
        try {
            DB::transaction(static function () use ($request, $server, $component, $attributes): void {
                if ($component->fill($attributes)->isDirty()) {
                    $component->save();
                    AdminAccount::audit('server.service_updated', $request->user(), serverId: $server->id);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['unit' => 'This service is already tracked on this server.']);
        }

        return redirect()->route('servers.show', $server);
    }

    public function destroy(Request $request, Server $server, ServerComponent $component): RedirectResponse
    {
        abort_unless($component->server_id === $server->id, 404);
        DB::transaction(static function () use ($request, $server, $component): void {
            $component->samples()->delete();
            $component->delete();
            AdminAccount::audit('server.service_removed', $request->user(), serverId: $server->id);
        });

        return redirect()->route('servers.show', $server);
    }

    /** @return array{unit: string, label: string|null, application_id: int|null} */
    private function validated(Request $request): array
    {
        /** @var array{unit: string, label: string|null, application_id: int|null} */
        return $request->validate([
            'unit' => ['required', 'string', 'regex:'.ServerComponent::UNIT_PATTERN],
            'label' => ['nullable', 'string', 'max:80'],
            'application_id' => ['nullable', 'integer', Rule::exists('applications', 'id')->whereNull('archived_at')],
        ]);
    }
}
