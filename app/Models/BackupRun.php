<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string|null $run_id
 * @property CarbonImmutable|null $scheduled_for
 * @property CarbonImmutable|null $first_received_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $finished_received_at
 * @property CarbonImmutable|null $missed_at
 * @property string|null $outcome
 * @property int|null $size_bytes
 */
final class BackupRun extends Model
{
    protected $fillable = ['run_id', 'scheduled_for', 'first_received_at', 'started_at', 'finished_at', 'finished_received_at', 'missed_at', 'outcome', 'size_bytes'];

    protected function casts(): array
    {
        return [
            'scheduled_for' => 'immutable_datetime',
            'first_received_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'finished_received_at' => 'immutable_datetime',
            'missed_at' => 'immutable_datetime',
            'size_bytes' => 'integer',
        ];
    }
}
