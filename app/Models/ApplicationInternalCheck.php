<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property CarbonImmutable $observed_at
 * @property string $database_status
 * @property string $storage_status
 */
final class ApplicationInternalCheck extends Model
{
    public const int FRESHNESS_MINUTES = 15;

    public const int RETENTION_DAYS = 30;

    public $timestamps = false;

    protected $fillable = ['report_id', 'package_version', 'observed_at', 'received_at', 'database_status', 'storage_status'];

    protected function casts(): array
    {
        return ['observed_at' => 'immutable_datetime', 'received_at' => 'immutable_datetime'];
    }
}
