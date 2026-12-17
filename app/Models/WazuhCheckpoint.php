<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property CarbonImmutable|null $completed_through
 * @property CarbonImmutable|null $window_end
 * @property list<int|string>|null $cursor
 * @property CarbonImmutable|null $last_success_at
 * @property CarbonImmutable|null $last_failure_at
 */
final class WazuhCheckpoint extends Model
{
    public $timestamps = false;

    protected $fillable = ['source_key', 'completed_through', 'window_end', 'cursor', 'last_success_at', 'last_failure_at'];

    protected function casts(): array
    {
        return [
            'completed_through' => 'immutable_datetime',
            'window_end' => 'immutable_datetime',
            'cursor' => 'array',
            'last_success_at' => 'immutable_datetime',
            'last_failure_at' => 'immutable_datetime',
        ];
    }
}
