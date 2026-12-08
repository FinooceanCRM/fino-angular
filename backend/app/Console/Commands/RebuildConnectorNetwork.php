<?php

namespace App\Console\Commands;

use App\Services\ConnectorLeadershipService;
use Illuminate\Console\Command;

class RebuildConnectorNetwork extends Command
{
    protected $signature = 'connectors:rebuild-network';

    protected $description = 'Recalculate network depth, network size and designation for every connector (safe to re-run).';

    public function handle(ConnectorLeadershipService $leadership): int
    {
        $result = $leadership->rebuildAll();

        $this->info("Checked {$result['connectors']} connectors, updated {$result['updated']}.");

        if ($result['unreachable'] > 0) {
            $this->warn("{$result['unreachable']} connectors are not reachable from a root (circular referral data) and were skipped.");
        }

        return self::SUCCESS;
    }
}
