<?php

namespace App\Support;

use App\Enums\PollMethod;
use App\Jobs\DiscoverInterfacesJob;
use App\Jobs\ReadNeighborsJob;
use App\Models\Device;
use App\Services\Polling\PollDispatcher;
use Illuminate\Support\Facades\DB;
use Laravel\Horizon\Contracts\MetricsRepository;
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
 *  - recommendation: whether any of those settings needs raising and to what, worked out from the
 *    figures above (PollingRecommendation).
 */
class PollingLoad
{
    /** How far back the batch times look. */
    public const WINDOW = 900;

    /** Database connections left alone when suggesting more workers (web requests, backups, psql). */
    private const KEEP_CONNECTIONS = 10;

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

        $pools = $this->pools();

        return [
            'pools' => $pools,
            'shards' => $this->shards($shards),
            'batches' => array_map(fn (string $kind): array => $this->batches($kind, $shards, $intervals[$kind]), PollStats::KINDS),
            'window_seconds' => self::WINDOW,
            'recommendation' => $this->recommendation($pools, $shards, $intervals),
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

    /**
     * @param  list<array<string, mixed>>  $pools
     * @param  array<string, int>  $intervals
     * @return array<string, mixed>
     */
    private function recommendation(array $pools, int $shards, array $intervals): array
    {
        $runs = [];
        foreach (PollStats::KINDS as $kind) {
            $runs[$kind] = PollStats::runsByShard($kind, $shards, self::WINDOW);
        }
        [$poll, $discover] = $pools;

        return PollingRecommendation::for(
            now: now()->getTimestamp(),
            startedAt: PollStats::startedAt(),
            window: self::WINDOW,
            shards: $shards,
            deviceIds: PollDispatcher::pollableIds()->map(fn ($id): int => (int) $id)->values()->all(),
            intervals: $intervals,
            runs: $runs,
            pollWorkers: $poll['configured'],
            pollRunning: $poll['running'],
            discoverWorkers: $discover['configured'],
            discoverDemand: $this->discoverDemand(),
            spareConnections: $this->spareConnections(),
        );
    }

    /**
     * How many workers discovery keeps busy: every device gets an interface discovery and a neighbour
     * read once an interval, at the average run times Horizon has measured. Null when it has none.
     */
    private function discoverDemand(): ?float
    {
        try {
            $metrics = app(MetricsRepository::class);
            $ms = $metrics->runtimeForJob(DiscoverInterfacesJob::class) + $metrics->runtimeForJob(ReadNeighborsJob::class);
        } catch (Throwable) {
            return null;
        }
        if ($ms <= 0) {
            return null;
        }
        $interval = max(60, $this->settings->getInt('poll.discover_interval', 600));

        // the devices LoopCommand discovers: those behind an agent are left to it
        $devices = Device::whereNull('agent_id')->whereIn('poll_method', PollMethod::throughputMethods())->count();

        return $devices * $ms / 1000 / $interval;
    }

    /** Database connections more workers could take, keeping some back. Null when it can't be read. */
    private function spareConnections(): ?int
    {
        try {
            if (DB::connection()->getDriverName() !== 'pgsql') {
                return null;
            }
            $row = DB::selectOne("select current_setting('max_connections')::int - current_setting('superuser_reserved_connections')::int as usable, (select sum(numbackends) from pg_stat_database)::int as used");
        } catch (Throwable) {
            return null;
        }

        return max(0, $row->usable - $row->used - self::KEEP_CONNECTIONS);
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
