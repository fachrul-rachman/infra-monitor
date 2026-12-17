<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $package_version
 * @property CarbonImmutable $observed_at
 * @property CarbonImmutable $received_at
 */
final class ApplicationHeartbeat extends Model
{
    public const int FRESHNESS_MINUTES = 3;

    public const int RETENTION_DAYS = 30;

    public $timestamps = false;

    protected $fillable = ['report_id', 'package_version', 'observed_at', 'received_at'];

    protected function casts(): array
    {
        return ['observed_at' => 'immutable_datetime', 'received_at' => 'immutable_datetime'];
    }
}
