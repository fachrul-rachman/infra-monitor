<?php

namespace App\Jobs;

use App\Models\Application;
use App\Models\DiscordDelivery;
use App\Models\Incident;
use App\Monitoring\DiscordWebhook;
use App\Support\AdminAccount;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

final class DeliverDiscordNotifications implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 45;

    public int $tries = 1;

    public int $uniqueFor = 90;

    public function handle(DiscordWebhook $webhook): void
    {
        $url = $webhook->url();
        $cache = Cache::store('database');
        $fingerprint = hash_hmac('sha256', config()->string('monitoring.discord_webhook'), config()->string('app.key'));
        DB::transaction(static function () use ($cache, $fingerprint): void {
            $previous = $cache->get('discord.webhook_fingerprint');
            if ($previous !== $fingerprint) {
                if ($previous !== null || config()->string('monitoring.discord_webhook') !== '') {
                    AdminAccount::audit('discord.configuration_changed');
                }
                $cache->forever('discord.webhook_fingerprint', $fingerprint);
            }
        });

        if (! config()->boolean('monitoring.discord_enabled') || $cache->has('discord.rate_limited')) {
            return;
        }

        $ids = DiscordDelivery::query()->where('status', 'pending')->where('available_at', '<=', now())
            ->orderBy('id')->limit(5)->pluck('id');

        foreach ($ids as $id) {
            $delivery = $this->claim((int) $id, $url !== null);
            if ($delivery === null || $url === null) {
                continue;
            }

            $limited = $this->send($delivery, $url);
            if ($limited !== null) {
                $cache->put('discord.rate_limited', true, $limited);
                break;
            }
        }
    }

    private function claim(int $id, bool $configured): ?DiscordDelivery
    {
        return DB::transaction(static function () use ($id, $configured): ?DiscordDelivery {
            $row = DiscordDelivery::query()->lockForUpdate()->find($id);
            if ($row === null || $row->status !== 'pending' || $row->available_at->isFuture()) {
                return null;
            }
            if (! $configured || $row->attempts >= 3) {
                $row->update(['status' => 'failed', 'failure' => $configured ? 'attempts_exhausted' : 'invalid_webhook']);

                return null;
            }
            if ($row->kind === 'resolved') {
                $opening = DiscordDelivery::query()->where('incident_id', $row->incident_id)->where('kind', 'opened')->first();
                if ($opening?->status !== 'sent') {
                    if ($opening?->status === 'pending') {
                        $row->update(['available_at' => now()->addMinute()]);
                    } else {
                        $row->update(['status' => 'skipped', 'failure' => 'opening_not_sent']);
                    }

                    return null;
                }
            }
            if ($row->kind === 'opened' && $row->attempts === 0 && $row->incident?->resolved_at !== null) {
                $row->update(['status' => 'skipped', 'failure' => 'resolved_before_delivery']);

                return null;
            }

            $row->update(['attempts' => $row->attempts + 1, 'available_at' => now()->addSeconds(90)]);

            return $row;
        });
    }

    private function send(DiscordDelivery $delivery, string $url): ?int
    {
        $retryAfter = null;
        $failure = 'transport_error';
        $retry = true;
        try {
            $response = Http::withoutRedirecting()->withOptions(['proxy' => ''])->connectTimeout(3)->timeout(5)->post($url.'?wait=true', [
                'content' => $this->message($delivery),
                'allowed_mentions' => ['parse' => []],
            ]);

            if ($response->successful()) {
                $delivery->update(['status' => 'sent', 'sent_at' => now(), 'failure' => null]);

                return null;
            }

            $code = $response->status();
            $failure = 'http_'.$code;
            $retry = $code === 429 || $code >= 500;
            if ($code === 429) {
                $value = $response->header('Retry-After');
                $bodyDelay = $response->json('retry_after');
                $seconds = is_numeric($value) ? (float) $value : (is_numeric($bodyDelay) ? (float) $bodyDelay : 60);
                $retryAfter = max(1, (int) ceil($seconds));
            }
        } catch (Throwable) {
            // HTTP client exceptions can contain the webhook URL. Persist only a fixed failure label.
        }

        $delivery->update([
            'status' => $retry && $delivery->attempts < 3 ? 'pending' : 'failed',
            'failure' => $failure,
            'available_at' => now()->addSeconds($retryAfter ?? (30 * (2 ** ($delivery->attempts - 1)))),
        ]);

        return $retryAfter;
    }

    // Only a plain host name is sent for an application, so a free-text name cannot inject text.
    private function applicationLabel(Application $application): string
    {
        $host = parse_url($application->url, PHP_URL_HOST);

        return is_string($host) && preg_match('/\A[a-zA-Z0-9.-]+\z/', $host) === 1 ? $host : 'Application #'.$application->id;
    }

    private function serverLabel(Incident $incident): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9 ._-]/', '', $incident->server->name ?? ''));

        return $name !== '' ? $name : 'Server #'.$incident->server_id;
    }

    private function backupLabel(Incident $incident): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9 ._-]/', '', $incident->backup->name ?? ''));

        return 'Backup '.($name !== '' ? $name : '#'.$incident->backup_definition_id);
    }

    /** @param array<string, mixed> $evidence */
    private function observed(string $kind, array $evidence): string
    {
        $labels = ['cpu' => 'CPU', 'memory' => 'Memory', 'disk' => 'Disk'];
        $percent = static fn (mixed $value, int $decimals): string => is_int($value) ? number_format($value / 100, $decimals).'%' : 'unavailable';

        return match ($kind) {
            'backup_run' => match ($evidence['status'] ?? null) {
                'Failed' => 'Scheduled backup failed',
                'Overdue' => 'Backup started but did not finish in time',
                default => 'No report for the scheduled backup',
            },
            'backup_size' => is_int($evidence['size_bytes'] ?? null) ? 'Backup size '.$this->size($evidence['size_bytes'])
                .(is_int($evidence['median_bytes'] ?? null) ? ' (usually about '.$this->size($evidence['median_bytes']).')' : '') : 'Backup size unavailable',
            'security_finding' => 'Critical Wazuh finding, rule '.(is_string($evidence['rule_id'] ?? null) && preg_match('/\A[a-zA-Z0-9_.:-]{1,128}\z/', $evidence['rule_id']) === 1 ? $evidence['rule_id'] : 'unknown'),
            'server_heartbeat' => 'No agent report for '.(is_int($evidence['freshness_minutes'] ?? null) ? $evidence['freshness_minutes'] : 3).' minutes',
            'server_resource' => ($labels[$evidence['metric'] ?? null] ?? 'Resource').' '.$percent($evidence['value'] ?? null, 1)
                .' (limit '.$percent($evidence['warning'] ?? null, 0).')',
            default => (is_string($evidence['outcome'] ?? null) ? $evidence['outcome'] : 'unknown')
                .(is_int($evidence['http_status'] ?? null) ? '; HTTP '.$evidence['http_status'] : ''),
        };
    }

    private function size(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = (int) min(count($units) - 1, floor(log(max($bytes, 1), 1024)));

        return $power === 0 ? $bytes.' B' : number_format($bytes / 1024 ** $power, 1).' '.($units[$power] ?? 'TB');
    }

    private function message(DiscordDelivery $delivery): string
    {
        if ($delivery->kind === 'test') {
            return 'Infra Monitor test notification.';
        }

        $incident = $delivery->incident;
        if (! $incident instanceof Incident) {
            return 'Infra Monitor incident notification.';
        }

        $resolved = $delivery->kind === 'resolved';
        $evidence = $resolved ? $incident->latest_evidence : $incident->opening_evidence;
        $asset = match (true) {
            $incident->application !== null => $this->applicationLabel($incident->application),
            $incident->server_id !== null => $this->serverLabel($incident),
            default => $this->backupLabel($incident),
        };
        $timestamp = ($resolved ? $incident->resolved_at : $incident->opened_at)?->toIso8601String();
        $openingSeverity = ($evidence['severity'] ?? null) === 'critical' ? 'Critical' : 'Warning';
        $summary = $resolved ? ($incident->kind === 'security_finding' ? 'Closed after review' : 'Recovered') : $openingSeverity.' incident';
        $parts = parse_url(config()->string('app.url'));
        $link = ($parts['scheme'] ?? null) === 'https' && isset($parts['host'])
            && preg_match('/\A[a-zA-Z0-9.-]+\z/', $parts['host']) === 1
            ? "\n".'https://'.$parts['host'].'/incidents/'.$incident->id : '';

        return "Infra Monitor | {$summary}\n{$asset} • {$timestamp}\nObserved: {$this->observed($incident->kind, $evidence)}\nCause unconfirmed.{$link}";
    }
}
