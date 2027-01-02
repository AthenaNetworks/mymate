<?php

namespace App\Jobs\Middleware;

use App\Support\PollStats;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * The poll batches' and ping sweeps' overlap guard: WithoutOverlapping with dontRelease() (a shard whose previous
 * batch is still running skips this tick rather than piling up), plus a count of those skips
 * for the Polling load block in Settings > Engine. A skip is a poll or a check that didn't happen, and
 * until now it left no trace anywhere.
 *
 * Same lock key as WithoutOverlapping (only handle() is replaced), so old and new workers still
 * exclude each other during a deploy.
 */
class SkipWhileShardBusy extends WithoutOverlapping
{
    public function __construct(string $key, private readonly string $kind, int $expiresAfter)
    {
        parent::__construct($key, 0, $expiresAfter);
        $this->dontRelease();
    }

    /**
     * @param  mixed  $job
     * @param  callable  $next
     */
    public function handle($job, $next)
    {
        $lock = Container::getInstance()->make(Cache::class)->lock(
            $this->getLockKey($job), $this->expiresAfter
        );

        if ($lock->get()) {
            try {
                $next($job);
            } finally {
                $lock->release();
            }

            return;
        }

        PollStats::recordSkip($this->kind);
    }
}
