<?php

namespace App\Console\Commands;

use App\Actions\Baselines\BuildBaselines;
use Illuminate\Console\Command;

/**
 * Rebuild the usual latency/loss figures for every device and the usual speed and traffic peak
 * for every WAN port. Runs nightly on the scheduler; safe to run by hand at any time, each run
 * replaces the last.
 */
class BuildBaselinesCommand extends Command
{
    protected $signature = 'mymate:baselines:build';

    protected $description = 'Rebuild device latency/loss baselines and WAN port baselines';

    public function handle(BuildBaselines $build): int
    {
        $started = microtime(true);
        $result = $build();

        $this->info(sprintf(
            'Baselines rebuilt for %d device(s) and %d WAN port(s) in %.1f s.',
            $result['devices'],
            $result['interfaces'],
            microtime(true) - $started,
        ));

        return self::SUCCESS;
    }
}
