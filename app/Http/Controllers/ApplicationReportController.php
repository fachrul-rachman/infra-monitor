<?php

namespace App\Http\Controllers;

use App\Models\Application;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ApplicationReportController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 4096, 413);

        $token = $request->bearerToken();
        abort_unless(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) === 1, 401);
        $hash = hash('sha256', $token);

        return DB::transaction(static function () use ($request, $hash): JsonResponse {
            $application = Application::query()->where('laravel_token_hash', $hash)->whereNull('archived_at')->lockForUpdate()->first();
            abort_if($application === null, 401);

            $report = Validator::make(['report' => $request->json()->all()], [
                'report' => ['required', 'array:schema_version,report_id,observed_at,package_version,checks'],
                'report.schema_version' => ['required', 'integer:strict', 'in:1'],
                'report.report_id' => ['required', 'uuid:4'],
                'report.observed_at' => ['required', 'date_format:Y-m-d\TH:i:s\Z'],
                'report.package_version' => ['required', 'string', 'max:24', 'regex:/\A[0-9]+\.[0-9]+\.[0-9]+\z/'],
                'report.checks' => ['sometimes', 'required', 'array:database,storage'],
                'report.checks.database' => ['required_with:report.checks', 'string', 'in:ok,failed,unsupported'],
                'report.checks.storage' => ['required_with:report.checks', 'string', 'in:ok,failed,unsupported'],
            ])->validate()['report'];

            $observedAt = CarbonImmutable::parse($report['observed_at']);
            $receivedAt = now()->toImmutable();
            $id = strtolower($report['report_id']);
            $reports = $application->heartbeats();
            $attributes = [
                'report_id' => $id,
                'package_version' => $report['package_version'],
                'observed_at' => $observedAt,
            ];
            if (isset($report['checks'])) {
                $reports = $application->internalChecks();
                $attributes['database_status'] = $report['checks']['database'];
                $attributes['storage_status'] = $report['checks']['storage'];
            }

            $existing = $reports->where('report_id', $id)->first();

            if ($existing !== null) {
                abort_if($existing->fill($attributes)->isDirty(), 409);

                return response()->json(['accepted' => true]);
            }

            $otherReports = isset($report['checks']) ? $application->heartbeats() : $application->internalChecks();
            abort_if($otherReports->where('report_id', $id)->exists(), 409);

            abort_if($observedAt->lt($receivedAt->subMinutes(5)) || $observedAt->gt($receivedAt->addSeconds(30)), 422);
            $reports->create([...$attributes, 'received_at' => $receivedAt]);

            return response()->json(['accepted' => true], 201);
        }, 3);
    }
}
