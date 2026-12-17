<?php

namespace App\Models;

use App\Monitoring\CheckOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $application_id
 * @property int $generation
 * @property CarbonImmutable $scheduled_at
 * @property CarbonImmutable $checked_at
 * @property CheckOutcome $outcome
 * @property int|null $http_status
 * @property int|null $latency_ms
 * @property CarbonImmutable|null $tls_expires_at
 * @property int $streak
 * @property string $confirmed_status
 */
#[Fillable([
    'application_id', 'generation', 'scheduled_at', 'checked_at', 'outcome',
    'http_status', 'latency_ms', 'tls_expires_at', 'streak', 'confirmed_status',
])]
class ExternalObservation extends Model
{
    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scheduled_at' => 'immutable_datetime',
            'checked_at' => 'immutable_datetime',
            'tls_expires_at' => 'immutable_datetime',
            'outcome' => CheckOutcome::class,
        ];
    }
}
