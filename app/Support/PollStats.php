<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Recent timings of the sharded poll batches, and how many were skipped, for the Polling load
 * block in Settings > Engine (PollingLoad). Best effort: a cache hiccup never touches a poll.
 *
 *  - Runs are kept per kind and shard, the last KEEP of them. Only one batch per shard runs at a
 *    time (the overlap lock), so each key has one writer and the read-modify-write can't race.
 *  - Skips (a batch dropped because its shard's previous one was still running) are counted in
 *    10 minute buckets with an atomic increment.
 */
final class PollStats
{
    /** The batch kinds: interface throughput and device metrics. */
    public const KINDS = ['interfaces', 'metrics'];

    /** Runs kept per shard: enough to fill PollingLoad::WINDOW (15 minutes) at a 5s interval. */
    private const KEEP = 200;

    private const BUCKET = 600;

    /** Record one finished batch. */
    public static function recordRun(string $kind, int $shard, float $seconds, int $devices): void
    {
        try {
            $key = self::runsKey($kind, $shard);
            $runs = Cache::get($key, []);
            $runs = is_array($runs) ? $runs : [];
            $runs[] = [now()->getTimestamp(), (int) round($seconds * 1000), $devices];
            Cache::put($key, array_slice($runs, -self::KEEP), now()->addHours(2));
        } catch (Throwable) {
            // best effort
        }
    }

    /** Count a batch that was dropped because its shard was still busy with the previous one. */
    public static function recordSkip(string $kind): void
    {
        try {
            $key = self::skipsKey($kind, intdiv(now()->getTimestamp(), self::BUCKET));
            Cache::add($key, 0, now()->addHours(2));
            Cache::increment($key);
        } catch (Throwable) {
            // best effort
        }
    }

    /**
     * Run times (ms) of the batches that finished in the last $seconds, across shards 0..$shards-1.
     *
     * @return list<int>
     */
    public static function runTimes(string $kind, int $shards, int $seconds): array
    {
        $since = now()->getTimestamp() - $seconds;
        $out = [];
        try {
            for ($shard = 0; $shard < $shards; $shard++) {
                $runs = Cache::get(self::runsKey($kind, $shard), []);
                foreach (is_array($runs) ? $runs : [] as $run) {
                    if (is_array($run) && ($run[0] ?? 0) >= $since) {
                        $out[] = (int) $run[1];
                    }
                }
            }
        } catch (Throwable) {
            return [];
        }

        return $out;
    }

    /** Batches skipped in roughly the last hour (the current 10 minute bucket and the five before). */
    public static function skipsLastHour(string $kind): int
    {
        $now = intdiv(now()->getTimestamp(), self::BUCKET);
        $total = 0;
        try {
            for ($b = $now - 5; $b <= $now; $b++) {
                $total += (int) Cache::get(self::skipsKey($kind, $b), 0);
            }
        } catch (Throwable) {
            return 0;
        }

        return $total;
    }

    private static function runsKey(string $kind, int $shard): string
    {
        return "mymate.pollstats.runs.{$kind}.{$shard}";
    }

    private static function skipsKey(string $kind, int $bucket): string
    {
        return "mymate.pollstats.skips.{$kind}.{$bucket}";
    }
}
