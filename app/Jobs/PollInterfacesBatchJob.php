<?php

namespace App\Jobs;

use App\Actions\Polling\PollInterfaces;
use App\Jobs\Middleware\SkipWhileShardBusy;
use App\Support\EngineLog;
use App\Support\PollStats;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Thin queue envelope: one throughput tick for one **shard** of the fleet (
 * scale-out). The loop dispatches one of these per shard each tick; the per-shard
 * overlap lock gives backpressure (a slow shard skips its next tick rather than
 * piling up) **and** cross-daemon safety (two dispatchers can't double-run a shard).
 */
class PollInterfacesBatchJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** @param  list<int>  $deviceIds */
    public function __construct(public int $shard, public array $deviceIds)
    {
        $this->onQueue('poll');
    }

    public function handle(PollInterfaces $poll): void
    {
        $started = microtime(true);
        try {
            $poll($this->deviceIds);
        } finally {
            // how long this shard's batch took, for the Polling load block in Settings > Engine
            PollStats::recordRun('interfaces', $this->shard, microtime(true) - $started, count($this->deviceIds));
        }
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        // a shard still busy with its previous batch skips this one (counted, see PollStats)
        return [new SkipWhileShardBusy("poll-shard-{$this->shard}", 'interfaces', 60)];
    }

    public function failed(Throwable $e): void
    {
        EngineLog::error('poll: batch job failed', [
            'shard' => $this->shard,
            'devices' => count($this->deviceIds),
            'exception' => $e::class,
            'error' => $e->getMessage(),
        ]);
    }
}
