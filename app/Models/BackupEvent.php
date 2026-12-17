<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $event_type
 * @property CarbonImmutable $observed_at
 */
final class BackupEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['backup_run_id', 'event_id', 'event_type', 'observed_at', 'received_at'];

    protected function casts(): array
    {
        return ['observed_at' => 'immutable_datetime', 'received_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<BackupRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(BackupRun::class, 'backup_run_id');
    }
}
