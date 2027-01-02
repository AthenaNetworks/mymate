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
    /** The batch kinds: up/down sweeps, interface throughput and device metrics. */
    public const KINDS = ['ping', 'interfaces', 'metrics'];

    /** The ones that run on the poll workers, in the poll shards. */
    public const POLL_KINDS = ['interfaces', 'metrics'];

    /** Runs kept per shard: enough to fill PollingLoad::WINDOW (15 minutes) at a 5s interval. */
    private const KEEP = 200;

    /** Ping sweeps can run every second. */
    private const KEEP_PING = 900;

    private const BUCKET = 600;

    private const STARTED_KEY = 'mymate.pollstats.started';

    /** The loop has (re)started. Times from the start-up rush aren't the normal load. */
    public static function markStarted(): void
    {
        try {
            Cache::forever(self::STARTED_KEY, now()->getTimestamp());
        } catch (Throwable) {
            // best effort
        }
    }

    /** Unix time the loop last started, or null when it isn't known. */
    public static function startedAt(): ?int
    {
        try {
            $at = Cache::get(self::STARTED_KEY);
        } catch (Throwable) {
            return null;
        }

        return $at === null ? null : (int) $at;
    }

    /** How many shards a kind's batches are split over. */
    public static function shardCount(string $kind): int
    {
        return max(1, (int) ($kind === 'ping' ? config('mymate.ping.shards', 1) : config('mymate.poll.shards', 16)));
    }

    /** Record one finished batch. */
    public static function recordRun(string $kind, int $shard, float $seconds, int $devices): void
    {
        try {
            $key = self::runsKey($kind, $shard);
            $runs = Cache::get($key, []);
            $runs = is_array($runs) ? $runs : [];
            // the shard count too: after it changes, the old batches say nothing about the new shards
            $runs[] = [now()->getTimestamp(), (int) round($seconds * 1000), $devices, self::shardCount($kind)];
            Cache::put($key, array_slice($runs, $kind === 'ping' ? -self::KEEP_PING : -self::KEEP), now()->addHours(2));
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

    /**
     * The batches of the last $seconds by shard, oldest first, leaving out any that ran under a
     * different shard count.
     *
     * @return array<int, list<array{int, int}>> shard => [unix time, ms]
     */
    public static function runsByShard(string $kind, int $shards, int $seconds): array
    {
        $since = now()->getTimestamp() - $seconds;
        $out = [];
        try {
            for ($shard = 0; $shard < $shards; $shard++) {
                $runs = Cache::get(self::runsKey($kind, $shard), []);
                foreach (is_array($runs) ? $runs : [] as $run) {
                    if (is_array($run) && ($run[0] ?? 0) >= $since && ($run[3] ?? null) === $shards) {
                        $out[$shard][] = [(int) $run[0], (int) $run[1]];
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
