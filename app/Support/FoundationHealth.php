<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class FoundationHealth
{
    /** @return array{database: bool, scheduler: bool, queue: bool} */
    public function checks(): array
    {
        $database = $this->available(static fn (): bool => DB::selectOne('SELECT 1') !== null);

        return [
            'database' => $database,
            'scheduler' => $database && $this->available(static fn (): bool => Cache::store('database')->get('foundation.scheduler') === true),
            'queue' => $database && $this->available(static fn (): bool => Cache::store('database')->get('foundation.queue') === true),
        ];
    }

    /** @param callable(): bool $check */
    private function available(callable $check): bool
    {
        try {
            return $check();
        } catch (Throwable) {
            return false;
        }
    }
}
