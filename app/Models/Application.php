<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property string $name
 * @property string $environment
 * @property string $url
 * @property CarbonImmutable|null $archived_at
 * @property bool $external_check_enabled
 * @property int $expected_http_status
 * @property int $external_check_generation
 * @property string|null $external_bearer_token
 * @property string|null $laravel_token_hash
 * @property int|null $server_id
 */
#[Fillable(['name', 'environment', 'url', 'external_check_enabled', 'expected_http_status', 'server_id', 'external_bearer_token'])]
class Application extends Model
{
    protected $hidden = ['laravel_token_hash', 'external_bearer_token'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'archived_at' => 'immutable_datetime',
            'external_check_enabled' => 'boolean',
            'expected_http_status' => 'integer',
            'external_check_generation' => 'integer',
            'external_bearer_token' => 'encrypted',
        ];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return HasMany<ExternalObservation, $this> */
    public function externalObservations(): HasMany
    {
        return $this->hasMany(ExternalObservation::class);
    }

    /** @return HasOne<ExternalObservation, $this> */
    public function latestExternalObservation(): HasOne
    {
        return $this->externalObservations()->one()->latestOfMany('scheduled_at');
    }

    /** @return HasMany<ApplicationHeartbeat, $this> */
    public function heartbeats(): HasMany
    {
        return $this->hasMany(ApplicationHeartbeat::class);
    }

    /** @return HasOne<ApplicationHeartbeat, $this> */
    public function latestHeartbeat(): HasOne
    {
        return $this->heartbeats()->one()->latestOfMany('observed_at');
    }

    /** @return HasMany<ApplicationInternalCheck, $this> */
    public function internalChecks(): HasMany
    {
        return $this->hasMany(ApplicationInternalCheck::class);
    }

    /** @return HasOne<ApplicationInternalCheck, $this> */
    public function latestInternalCheck(): HasOne
    {
        return $this->internalChecks()->one()->latestOfMany('observed_at');
    }

    /** @return HasMany<ServerComponent, $this> */
    public function components(): HasMany
    {
        return $this->hasMany(ServerComponent::class);
    }

    /** @return HasOne<Incident, $this> */
    public function activeIncident(): HasOne
    {
        return $this->hasOne(Incident::class)->where('active_slot', 1);
    }
}
