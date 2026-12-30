<?php

namespace App\Console\Commands;

use App\Actions\Topology\CheckTopology;
use App\Http\Controllers\Api\TopologyController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Check every site's recorded parents and links against the MAC tables and LLDP reports, count the
 * reads that agree, and keep the results for the Topologies page's lists. Runs on the scheduler;
 * safe to run by hand. It never changes a parent or a link.
 */
class CheckTopologyCommand extends Command
{
    protected $signature = 'mymate:topology:check';

    protected $description = 'Check recorded parents and links against what the network reports (changes nothing)';

    public function handle(CheckTopology $check): int
    {
        $results = $check->record();
        Cache::put(TopologyController::CACHE_KEY, $results, TopologyController::CACHE_SECONDS);

        $counts = array_count_values(array_column($results, 'result'));
        ksort($counts);
        $this->info(count($results).' device(s) checked: '.(implode(', ', array_map(fn ($k, $n) => "{$n} {$k}", array_keys($counts), $counts)) ?: 'none').'.');

        return self::SUCCESS;
    }
}
