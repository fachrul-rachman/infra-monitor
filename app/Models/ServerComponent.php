<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A service on a server whose CPU and memory the owner chose to track, such as a systemd unit.
 *
 * @property int $id
 * @property int $server_id
 * @property string $unit
 * @property string|null $label
 * @property int|null $application_id
 * @property CarbonImmutable|null $updated_at
 * @property ServerComponentSample|null $latestSample
 */
final class ServerComponent extends Model
{
    /** Most services one server may track. */
    public const int MAX_PER_SERVER = 20;

    /** A systemd service or scope name such as nginx.service, or a Docker container as docker:container-name. */
    public const string UNIT_PATTERN = '/\A(?:[a-zA-Z0-9:_.@\\-]{1,93}\.(?:service|scope)|docker:[a-zA-Z0-9][a-zA-Z0-9_.\\-]{0,62})\z/';

    protected $fillable = ['unit', 'label', 'application_id'];

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Application, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /** @return HasMany<ServerComponentSample, $this> */
    public function samples(): HasMany
    {
        return $this->hasMany(ServerComponentSample::class);
    }

    /** @return HasOne<ServerComponentSample, $this> */
    public function latestSample(): HasOne
    {
        return $this->hasOne(ServerComponentSample::class)->latestOfMany('observed_at');
    }
}
