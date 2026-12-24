<?php

namespace App\Jobs;

use App\Actions\Polling\PollDeviceMetrics;
use App\Jobs\Middleware\SkipWhileShardBusy;
use App\Support\EngineLog;
use App\Support\PollStats;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Queue envelope: one device-metrics tick for one shard of the fleet - the cpu/mem/temp
 * sibling of PollInterfacesBatchJob. Per-shard overlap lock gives backpressure (a slow
 * shard skips its next tick) and cross-daemon safety.
 */
class PollDeviceMetricsBatchJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** @param  list<int>  $deviceIds */
    public function __construct(public int $shard, public array $deviceIds)
    {
        $this->onQueue('poll');
    }

    public function handle(PollDeviceMetrics $poll): void
    {
        $started = microtime(true);
        try {
            $poll($this->deviceIds);
        } finally {
            // how long this shard's batch took, for the Polling load block in Settings > Engine
            PollStats::recordRun('metrics', $this->shard, microtime(true) - $started, count($this->deviceIds));
        }
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        // a shard still busy with its previous batch skips this one (counted, see PollStats)
        return [new SkipWhileShardBusy("metrics-shard-{$this->shard}", 'metrics', 60)];
    }

    public function failed(Throwable $e): void
    {
        EngineLog::error('metrics: batch job failed', [
            'shard' => $this->shard,
            'devices' => count($this->deviceIds),
            'exception' => $e::class,
            'error' => $e->getMessage(),
        ]);
    }
}
