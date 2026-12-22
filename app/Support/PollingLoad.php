<?php

namespace App\Support;

use App\Services\Polling\PollDispatcher;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Throwable;

/**
 * How busy the polling workers are, for the read-only Polling load block in Settings > Engine,
 * so an admin can tell when MYMATE_POLL_PROCESSES / MYMATE_POLL_SHARDS need raising. The worker
 * and shard counts are env settings (they're a deployment decision: workers need a Horizon
 * restart and each holds a database connection), so nothing here is editable.
 *
 *  - pools: the configured worker limit for the poll and discover queues, and from Horizon's
 *    live workload the workers running, jobs waiting and Horizon's estimate of the wait.
 *  - shards: how many, and how the polled devices spread over them.
 *  - batches: per kind (interfaces, metrics) the recent batch times against the interval they
 *    have to fit in, and how many were skipped because the shard's previous one was still running.
 */
class PollingLoad
{
    /** How far back the batch times look. */
    public const WINDOW = 900;

    /** Horizon supervisor => [queue, env variable]. */
    private const POOLS = [
        'poll' => ['supervisor-poll', 'MYMATE_POLL_PROCESSES'],
        'discover' => ['supervisor-discover', 'MYMATE_DISCOVER_PROCESSES'],
    ];

    public function __construct(private readonly Settings $settings) {}

    /** @return array<string, mixed> */
    public function report(): array
    {
        $shards = max(1, (int) config('mymate.poll.shards', 16));
        $intervals = [
            'interfaces' => max(1, $this->settings->getInt('poll.interval', 12)),
            'metrics' => max(5, (int) config('mymate.device_metrics.interval', 30)),
        ];

        return [
            'pools' => $this->pools(),
            'shards' => $this->shards($shards),
            'batches' => array_map(fn (string $kind): array => $this->batches($kind, $shards, $intervals[$kind]), PollStats::KINDS),
            'window_seconds' => self::WINDOW,
        ];
    }

    /**
     * The worker limit a supervisor gets in this environment: Horizon lays the environment's
     * block (or the '*' one) over the defaults.
     */
    public static function configuredProcesses(string $supervisor): ?int
    {
        $env = app()->environment();
        $value = config("horizon.environments.{$env}.{$supervisor}.maxProcesses")
            ?? config("horizon.environments.*.{$supervisor}.maxProcesses")
            ?? config("horizon.defaults.{$supervisor}.maxProcesses");

        return $value === null ? null : (int) $value;
    }

    /** @return list<array<string, mixed>> */
    private function pools(): array
    {
        $workload = [];
        try {
            foreach (app(WorkloadRepository::class)->get() as $row) {
                $workload[$row['name']] = $row;
            }
            $live = true;
        } catch (Throwable) {
            $live = false; // Horizon / Redis unreachable: show the limits, leave the live figures out
        }

        $out = [];
        foreach (self::POOLS as $queue => [$supervisor, $env]) {
            $row = $workload[$queue] ?? null;
            $out[] = [
                'queue' => $queue,
                'env' => $env,
                'configured' => self::configuredProcesses($supervisor),
                // null = unknown (Horizon unreachable); a queue Horizon isn't running has 0
                'running' => $live ? (int) ($row['processes'] ?? 0) : null,
                'waiting' => $live ? (int) ($row['length'] ?? 0) : null,
                'wait_seconds' => $live ? (int) round((float) ($row['wait'] ?? 0)) : null,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function shards(int $shards): array
    {
        $counts = array_fill(0, $shards, 0);
        $ids = PollDispatcher::pollableIds();
        foreach ($ids as $id) {
            $counts[PollDispatcher::shardOf((int) $id, $shards)]++;
        }

        return [
            'count' => $shards,
            'env' => 'MYMATE_POLL_SHARDS',
            'devices' => $ids->count(),
            'per_shard_avg' => round($ids->count() / $shards, 1),
            'per_shard_max' => max($counts),
        ];
    }

    /** @return array<string, mixed> */
    private function batches(string $kind, int $shards, int $interval): array
    {
        $times = PollStats::runTimes($kind, $shards, self::WINDOW);
        sort($times);
        $n = count($times);

        return [
            'kind' => $kind,
            'interval_seconds' => $interval,
            'runs' => $n,
            'typical_ms' => $n > 0 ? $times[intdiv($n, 2)] : null,
            'worst_ms' => $n > 0 ? $times[$n - 1] : null,
            'skipped_last_hour' => PollStats::skipsLastHour($kind),
        ];
    }
}
