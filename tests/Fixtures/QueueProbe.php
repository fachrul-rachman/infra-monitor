<?php

namespace Tests\Fixtures;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class QueueProbe implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $backoff = 0;

    public function __construct(public string $marker, public bool $alwaysFail = false) {}

    public function handle(): void
    {
        Cache::store('database')->put($this->marker, $this->attempts(), 300);

        if ($this->alwaysFail || $this->attempts() === 1) {
            throw new RuntimeException('Controlled queue probe failure');
        }
    }
}
