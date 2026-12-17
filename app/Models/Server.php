<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property string $name
 * @property string $environment
 * @property string|null $agent_token_hash
 * @property string|null $wazuh_source_key
 * @property string|null $wazuh_agent_id
 * @property CarbonImmutable|null $wazuh_mapped_at
 * @property CarbonImmutable|null $archived_at
 */
#[Fillable(['name', 'environment'])]
final class Server extends Model
{
    protected $hidden = ['agent_token_hash', 'wazuh_source_key'];

    protected function casts(): array
    {
        return ['archived_at' => 'immutable_datetime', 'wazuh_mapped_at' => 'immutable_datetime'];
    }

    /** @return HasMany<Application, $this> */
    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    /** @return HasMany<ServerComponent, $this> */
    public function components(): HasMany
    {
        return $this->hasMany(ServerComponent::class);
    }

    /** @return HasMany<ServerReport, $this> */
    public function reports(): HasMany
    {
        return $this->hasMany(ServerReport::class);
    }

    /** @return HasOne<ServerReport, $this> */
    public function latestReport(): HasOne
    {
        return $this->reports()->one()->latestOfMany('observed_at');
    }

    /** @return HasMany<Incident, $this> */
    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }

    /** @return HasMany<Incident, $this> */
    public function activeIncidents(): HasMany
    {
        return $this->incidents()->where('active_slot', 1);
    }

    /** @return HasMany<Incident, $this> */
    public function heartbeatIncidents(): HasMany
    {
        return $this->incidents()->where('kind', 'server_heartbeat');
    }

    /** @return HasOne<Incident, $this> */
    public function activeHeartbeatIncident(): HasOne
    {
        return $this->hasOne(Incident::class)->where('kind', 'server_heartbeat')->where('active_slot', 1);
    }
}
