<?php

namespace App\Jobs;

use App\Actions\Polling\PingFleet;
use App\Jobs\Middleware\SkipWhileShardBusy;
use App\Support\EngineLog;
use App\Support\PollStats;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

// Thin queue envelope: configures the queue/overlap and delegates to the Action.
// One job per shard (PingDispatcher fans them out); shard 0 with deviceIds=null = whole fleet.
class PingSweepJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * @param  list<int>|null  $deviceIds  the shard's device ids (null = whole fleet, one sweep)
     * @param  int  $shard  shard index, used only to key the overlap lock so shards don't block each other
     */
    public function __construct(
        private ?array $deviceIds = null,
        private int $shard = 0,
    ) {
        $this->onQueue('ping');
    }

    // NOTE all property reads below use `??` (isset-safe): a job serialized by a
    // pre-sharding deploy - or by a still-running old `mymate:loop` - has neither
    // property in its payload, and unserialization skips the constructor, so a direct
    // read of an uninitialized typed property throws and kills every sweep until the
    // dispatcher is restarted. With the guards, an old-style payload degrades to the
    // original whole-fleet sweep instead.

    public function handle(PingFleet $pingFleet): void
    {
        $started = microtime(true);
        try {
            $pingFleet($this->deviceIds ?? null);
        } finally {
            // how long this shard's sweep took, for the Polling load block in Settings > Engine
            PollStats::recordRun('ping', $this->shard ?? 0, microtime(true) - $started, count($this->deviceIds ?? []));
        }
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        // Never let a shard's sweeps pile up if one runs long; skip (don't release) overlaps,
        // and count them (PollStats).
        // Keyed per shard so shards run in parallel; expiry tracks the fping process timeout so
        // a wedged sweep can't hold the lock forever.
        $expire = max(30, (int) config('mymate.ping.process_timeout', 30) + 5);

        return [new SkipWhileShardBusy('ping-sweep-'.($this->shard ?? 0), 'ping', $expire)];
    }

    public function failed(Throwable $e): void
    {
        EngineLog::error('ping: sweep job failed', [
            'shard' => $this->shard ?? 0,
            'exception' => $e::class,
            'error' => $e->getMessage(),
        ]);
    }
}
