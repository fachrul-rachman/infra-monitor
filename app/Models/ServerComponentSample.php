<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $server_component_id
 * @property CarbonImmutable $observed_at
 * @property int|null $cpu_usec
 * @property int|null $memory_bytes
 * @property int|null $cpu
 */
final class ServerComponentSample extends Model
{
    public $timestamps = false;

    protected $fillable = ['server_component_id', 'observed_at', 'cpu_usec', 'memory_bytes', 'cpu'];

    protected function casts(): array
    {
        return ['observed_at' => 'immutable_datetime'];
    }
}
