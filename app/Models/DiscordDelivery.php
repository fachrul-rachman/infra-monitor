<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $incident_id
 * @property string $kind
 * @property string $status
 * @property int $attempts
 * @property CarbonImmutable $available_at
 * @property CarbonImmutable|null $sent_at
 * @property string|null $failure
 */
final class DiscordDelivery extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['available_at' => 'immutable_datetime', 'sent_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Incident, $this> */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    public static function enqueue(string $kind, ?int $incidentId = null): void
    {
        self::query()->create([
            'kind' => $kind, 'incident_id' => $incidentId, 'status' => 'pending',
            'available_at' => now(), 'created_at' => now(),
        ]);
    }
}
