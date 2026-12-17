<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string $environment
 * @property string $daily_time
 * @property string $timezone
 * @property string|null $token_hash
 * @property CarbonImmutable $schedule_since
 * @property CarbonImmutable $next_evaluation_at
 * @property CarbonImmutable|null $archived_at
 */
final class BackupDefinition extends Model
{
    protected $fillable = ['name', 'environment', 'daily_time', 'timezone'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'schedule_since' => 'immutable_datetime',
            'next_evaluation_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
        ];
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

    /** @return HasMany<BackupRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(BackupRun::class);
    }

    /** @return HasMany<BackupEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(BackupEvent::class);
    }
}
