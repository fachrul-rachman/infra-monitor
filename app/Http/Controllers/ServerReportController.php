<?php

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\ServerComponent;
use App\Monitoring\ServerComponents;
use App\Monitoring\ServerHeartbeat;
use App\Monitoring\ServerResources;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ServerReportController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 8192, 413);

        $token = $request->bearerToken();
        abort_unless(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) === 1, 401);
        $hash = hash('sha256', $token);

        return DB::transaction(static function () use ($request, $hash): JsonResponse {
            $server = Server::query()->where('agent_token_hash', $hash)->whereNull('archived_at')->lockForUpdate()->first();
            abort_if($server === null, 401);

            $metric = ['present', 'nullable', 'integer:strict', 'between:0,10000'];
            $input = Validator::make(['envelope' => $request->json()->all()], [
                'envelope' => ['required', 'array:schema_version,report_id,observed_at,agent_version,resources,permission_denied,services'],
                'envelope.schema_version' => ['required', 'integer:strict', 'in:1'],
                'envelope.report_id' => ['required', 'uuid:4'],
                'envelope.observed_at' => ['required', 'date_format:Y-m-d\TH:i:s\Z'],
                'envelope.agent_version' => ['required', 'string', 'max:24', 'regex:/\A[0-9]+\.[0-9]+\.[0-9]+\z/'],
                'envelope.resources' => ['required', 'array:cpu,memory,disk'],
                'envelope.resources.cpu' => $metric,
                'envelope.resources.memory' => $metric,
                'envelope.resources.disk' => $metric,
                'envelope.permission_denied' => ['present', 'array', 'list', 'max:3'],
                'envelope.permission_denied.*' => ['required', 'string', 'distinct', 'in:cpu,memory,disk'],
                'envelope.services' => ['sometimes', 'array', 'list', 'max:'.ServerComponent::MAX_PER_SERVER],
                'envelope.services.*' => ['required', 'array:name,cpu_usec,memory_bytes'],
                'envelope.services.*.name' => ['required', 'string', 'distinct', 'regex:'.ServerComponent::UNIT_PATTERN],
                'envelope.services.*.cpu_usec' => ['present', 'nullable', 'integer:strict', 'min:0', 'max:1000000000000000000'],
                'envelope.services.*.memory_bytes' => ['present', 'nullable', 'integer:strict', 'min:0', 'max:1000000000000000'],
            ])->validate()['envelope'];

            $denied = $input['permission_denied'];
            sort($denied);
            foreach ($denied as $resource) {
                abort_if($input['resources'][$resource] !== null, 422);
            }

            $observedAt = CarbonImmutable::parse($input['observed_at']);
            $receivedAt = now()->toImmutable();
            $attributes = [
                'report_id' => strtolower($input['report_id']),
                'agent_version' => $input['agent_version'],
                'observed_at' => $observedAt,
                'cpu' => $input['resources']['cpu'],
                'memory' => $input['resources']['memory'],
                'disk' => $input['resources']['disk'],
                'permission_denied' => $denied,
            ];

            $existing = $server->reports()->where('report_id', $attributes['report_id'])->first();
            if ($existing !== null) {
                $existing->fill($attributes);
                abort_if($existing->isDirty(), 409);

                return response()->json(['accepted' => true, 'services' => self::services($server)]);
            }

            abort_if($observedAt->lt($receivedAt->subMinutes(5)) || $observedAt->gt($receivedAt->addSeconds(30)), 422);
            $previous = $server->latestReport()->first();
            ServerHeartbeat::openIfStale($server, $previous, $receivedAt);
            $report = $server->reports()->create([...$attributes, 'received_at' => $receivedAt]);
            ServerHeartbeat::recover($server, $report, $previous, $receivedAt);
            ServerResources::record($server);
            ServerComponents::record($server, $observedAt, $input['services'] ?? []);

            return response()->json(['accepted' => true, 'services' => self::services($server)], 201);
        }, 3);
    }

    /**
     * The services the owner registered for this server, so the agent knows which ones to read. Names only.
     *
     * @return list<string>
     */
    private static function services(Server $server): array
    {
        return array_values($server->components()->orderBy('unit')->pluck('unit')->map(static fn (mixed $unit): string => (string) $unit)->all());
    }
}
