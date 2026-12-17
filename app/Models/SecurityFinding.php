<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $server_id
 * @property string $severity
 * @property string $agent_id
 * @property string $event_id
 * @property string $rule_id
 * @property CarbonImmutable $observed_at
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $closed_at
 * @property string|null $closure_reason
 */
final class SecurityFinding extends Model
{
    public const int CLOSED_RETENTION_DAYS = 90;

    public $timestamps = false;

    protected $fillable = ['server_id', 'source_key', 'agent_id', 'event_id', 'rule_id', 'severity', 'observed_at', 'received_at', 'closed_at', 'closed_by', 'closure_reason'];

    protected function casts(): array
    {
        return [
            'observed_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public static function pruneClosed(): void
    {
        self::query()->where('closed_at', '<', now()->subDays(self::CLOSED_RETENTION_DAYS))->delete();
    }
}
