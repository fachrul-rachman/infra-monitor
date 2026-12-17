<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $report_id
 * @property string $agent_version
 * @property CarbonImmutable $observed_at
 * @property CarbonImmutable $received_at
 * @property int|null $cpu
 * @property int|null $memory
 * @property int|null $disk
 * @property list<string> $permission_denied
 */
final class ServerReport extends Model
{
    public $timestamps = false;

    protected $fillable = ['report_id', 'agent_version', 'observed_at', 'received_at', 'cpu', 'memory', 'disk', 'permission_denied'];

    protected function casts(): array
    {
        return [
            'observed_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'cpu' => 'integer',
            'memory' => 'integer',
            'disk' => 'integer',
            'permission_denied' => 'array',
        ];
    }
}
