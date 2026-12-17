<?php

namespace App\Console\Commands;

use App\Monitoring\WazuhSync;
use Illuminate\Console\Command;

final class SyncWazuhFindings extends Command
{
    protected $signature = 'monitor:wazuh-sync';

    protected $description = 'Read findings from the configured Wazuh 5 Indexer';

    public function handle(WazuhSync $sync): int
    {
        if (! config()->boolean('wazuh.enabled')) {
            $this->info('Wazuh polling is disabled.');

            return self::SUCCESS;
        }

        if (! $sync->run()) {
            $this->error('Wazuh polling could not complete. Check the source configuration and coverage.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
