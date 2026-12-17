<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int|null $application_id
 * @property int|null $server_id
 * @property int|null $backup_definition_id
 * @property string $kind
 * @property string $fingerprint
 * @property Application|null $application
 * @property Server|null $server
 * @property BackupDefinition|null $backup
 * @property int|null $active_slot
 * @property string $severity
 * @property CarbonImmutable $opened_at
 * @property CarbonImmutable $last_observed_at
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable|null $escalated_at
 * @property CarbonImmutable|null $acknowledged_at
 * @property array<string,mixed> $opening_evidence
 * @property array<string,mixed> $latest_evidence
 */
final class Incident extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $appends = ['asset'];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            'opened_at' => 'immutable_datetime',
            'last_observed_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'escalated_at' => 'immutable_datetime',
            'acknowledged_at' => 'immutable_datetime',
            'opening_evidence' => 'array',
            'latest_evidence' => 'array',
        ];
    }

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<BackupDefinition, $this> */
    public function backup(): BelongsTo
    {
        return $this->belongsTo(BackupDefinition::class, 'backup_definition_id');
    }

    /**
     * The asset the incident is about. Load `application`, `server` and `backup` first.
     *
     * @return Attribute<array{kind: string, id: int|null, name: string}, never>
     */
    protected function asset(): Attribute
    {
        return Attribute::get(fn (): array => $this->application_id !== null
            ? ['kind' => 'application', 'id' => $this->application_id, 'name' => $this->application->name ?? '']
            : ($this->server_id !== null
                ? ['kind' => 'server', 'id' => $this->server_id, 'name' => $this->server->name ?? '']
                : ['kind' => 'backup', 'id' => $this->backup_definition_id, 'name' => $this->backup->name ?? '']));
    }

    /** One stable identity per problem, such as `server_resource:server:3:cpu`. */
    public static function fingerprint(string $kind, string $subject, int $id, ?string $detail = null): string
    {
        return $kind.':'.$subject.':'.$id.($detail === null ? '' : ':'.$detail);
    }

    /** @return HasMany<DiscordDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(DiscordDelivery::class);
    }
}
