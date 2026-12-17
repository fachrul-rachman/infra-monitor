<?php

namespace InfraMonitor\LaravelMonitor;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ProbeApplication extends Command
{
    protected $signature = 'infra-monitor:probe {check}';

    protected function configure(): void
    {
        $this->setHidden(true);
    }

    public function handle(): int
    {
        try {
            return match ($this->argument('check')) {
                'database' => $this->database(),
                'storage' => $this->storage(),
                default => self::INVALID,
            };
        } catch (Throwable) {
            return self::FAILURE;
        }
    }

    private function database(): int
    {
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['pgsql', 'mysql', 'mariadb'], true)) {
            return self::INVALID;
        }

        return $connection->selectOne('SELECT 1') === null ? self::FAILURE : self::SUCCESS;
    }

    private function storage(): int
    {
        $root = config('filesystems.disks.local.root');
        if (config('filesystems.disks.local.driver') !== 'local' || ! is_string($root)
            || preg_match('~\A(?:/(?!/)|[a-z]:[\\\\/])~i', $root) !== 1) {
            return self::INVALID;
        }

        return is_dir($root) && is_readable($root) ? self::SUCCESS : self::FAILURE;
    }
}
