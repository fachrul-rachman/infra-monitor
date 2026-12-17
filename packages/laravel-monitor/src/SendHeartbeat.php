<?php

namespace InfraMonitor\LaravelMonitor;

use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

final class SendHeartbeat extends Command
{
    protected $signature = 'infra-monitor:heartbeat {--internal : Send database and local storage results}';

    protected $description = 'Send a Laravel scheduler heartbeat to Infra Monitor';

    public function handle(HeartbeatTransport $transport): int
    {
        $internal = $this->option('internal');
        if (config('infra-monitor.enabled') !== true || ($internal && config('infra-monitor.internal_checks') !== true)) {
            $this->info('Infra Monitor reporting is disabled.');

            return self::SUCCESS;
        }

        $origin = config('infra-monitor.origin');
        $token = config('infra-monitor.token');
        $version = ltrim(InstalledVersions::getPrettyVersion('infra-monitor/laravel-monitor') ?? '', 'v');

        if (! is_string($origin) || preg_match('/\Ahttps:\/\/([a-z0-9.-]+\.[a-z][a-z0-9-]*)\/?\z/i', $origin, $host) !== 1
            || filter_var($host[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || ! is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1
            || strlen($version) > 24 || preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version) !== 1) {
            $this->error('Infra Monitor requires a valid HTTPS origin, a scoped token and a versioned package.');

            return self::FAILURE;
        }

        try {
            $report = [
                'schema_version' => 1,
                'report_id' => (string) Str::uuid(),
                'observed_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'package_version' => $version,
            ];
            if ($internal) {
                $report['checks'] = [
                    'database' => $this->probe('database'),
                    'storage' => $this->probe('storage'),
                ];
            }
            $body = json_encode($report, JSON_THROW_ON_ERROR);

            if ($transport->send(rtrim($origin, '/').'/api/v1/application-reports', $token, $body)) {
                $this->info('Infra Monitor heartbeat accepted.');

                return self::SUCCESS;
            }
        } catch (Throwable) {
            // Keep transport details, credentials and response bodies out of host exception reporting.
        }

        $this->error('Infra Monitor heartbeat delivery failed.');

        return self::FAILURE;
    }

    private function probe(string $check): string
    {
        try {
            $process = new Process([PHP_BINARY, base_path('artisan'), 'infra-monitor:probe', $check, '--no-interaction'], base_path());
            $process->setTimeout(3);
            $process->disableOutput();

            return match ($process->run()) {
                self::SUCCESS => 'ok',
                self::INVALID => 'unsupported',
                default => 'failed',
            };
        } catch (Throwable) {
            return 'failed';
        }
    }
}
