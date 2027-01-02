<?php

namespace App\Support;

use App\Enums\PollMethod;
use App\Jobs\DiscoverInterfacesJob;
use App\Jobs\ReadNeighborsJob;
use App\Models\Agent;
use App\Models\Device;
use App\Services\Ping\FpingRunner;
use App\Services\Ping\Pinger;
use App\Services\Polling\PingDispatcher;
use App\Services\Polling\PollDispatcher;
use Illuminate\Support\Facades\DB;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Throwable;

/**
 * How busy the polling workers are, for the read-only Polling load block in Settings > Engine,
 * so an admin can tell when MYMATE_POLL_PROCESSES, MYMATE_PING_PROCESSES and the like need raising. The worker
 * and shard counts are env settings (they're a deployment decision: workers need a Horizon
 * restart and each holds a database connection), so nothing here is editable.
 *
 *  - pools: the configured worker limit for the ping, poll and discover queues (and the agent one
 *    when there are agents), and from Horizon's live workload the workers running, jobs waiting,
 *    Horizon's estimate of the wait, and whether that means the queue isn't keeping up.
 *  - shards: how many, and how the polled devices spread over them.
 *  - batches: per kind (ping, interfaces, metrics) the recent batch times against the interval they
 *    have to fit in, and how many were skipped because the shard's previous one was still running.
 *  - memory: what the workers use, per pool and for every queue together, and what the server has
 *    available (WorkerMemory).
 *  - recommendation: whether any of those settings needs raising and to what, worked out from the
 *    figures above (PollingRecommendation).
 */
class PollingLoad
{
    /** How far back the batch times look. */
    public const WINDOW = 900;

    /** Database connections left alone when suggesting more workers (web requests, backups, psql). */
    private const KEEP_CONNECTIONS = 10;

    /** Memory to leave available when suggesting more workers, in bytes. */
    private const KEEP_MEMORY = 512 * 1024 ** 2;

    /** Agent results waiting longer than this mean the site's state on screen is out of date. */
    private const AGENT_WAIT = 30;

    /** Queue => [Horizon supervisor, env variable; null = fixed on purpose]. */
    private const POOLS = [
        'ping' => ['supervisor-ping', 'MYMATE_PING_PROCESSES'],
        'poll' => ['supervisor-poll', 'MYMATE_POLL_PROCESSES'],
        'discover' => ['supervisor-discover', 'MYMATE_DISCOVER_PROCESSES'],
        'agent' => ['supervisor-agent', null],
    ];

    public function __construct(private readonly Settings $settings) {}

    /** @return array<string, mixed> */
    public function report(): array
    {
        $shards = PollStats::shardCount('interfaces');
        $intervals = [
            // what the loop ticks at: the global ping interval, or a map's own when that's faster
            'ping' => app(PingDispatcher::class)->baseInterval($this->settings->getInt('ping.interval', 5)),
            'interfaces' => max(1, $this->settings->getInt('poll.interval', 12)),
            'metrics' => max(5, (int) config('mymate.device_metrics.interval', 30)),
        ];

        $pools = $this->pools($intervals['ping']);

        return $this->withMemory([
            'pools' => $pools,
            'shards' => $this->shards($shards),
            'batches' => array_map(fn (string $kind): array => $this->batches($kind, PollStats::shardCount($kind), $intervals[$kind]), PollStats::KINDS),
            'window_seconds' => self::WINDOW,
            'recommendation' => $this->recommendation($pools, $shards, $intervals),
        ]);
    }

    /**
     * Adds what the workers use and the server has free, and what each suggested change would take.
     * All null when it can't be read (WorkerMemory).
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function withMemory(array $report): array
    {
        $memory = app(WorkerMemory::class)->read();
        foreach ($report['pools'] as &$pool) {
            $pool['memory'] = $memory['queues'][$pool['queue']] ?? null;
        }
        unset($pool);

        $pools = array_column($report['pools'], null, 'env');
        $needed = 0;
        foreach ($report['recommendation']['changes'] as &$change) {
            $pool = $pools[$change['env']] ?? null; // none for the shard counts, which take no memory
            // Workers that haven't started yet still have to get theirs.
            $change['memory_bytes'] = ($pool['memory'] ?? null) === null ? null
                : max(0, $change['suggested'] - ($pool['running'] ?? $change['current'])) * $pool['memory']['average_bytes'];
            $needed += (int) $change['memory_bytes'];
        }
        unset($change);

        $free = $memory['available_bytes'] ?? null;
        if ($needed > 0 && $free !== null && $needed + self::KEEP_MEMORY > $free) {
            $report['recommendation']['notes'][] = sprintf(
                'The extra workers need about %s of memory and the server has %s available, which leaves too little to spare. Add memory first.',
                WorkerMemory::format($needed), WorkerMemory::format($free),
            );
        }
        unset($memory['queues']);

        return $report + ['memory' => $memory];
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
    private function pools(int $pingInterval): array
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
            if ($queue === 'agent' && ! Agent::query()->exists()) {
                continue;
            }
            $row = $workload[$queue] ?? null;
            $configured = self::configuredProcesses($supervisor);
            $running = (int) ($row['processes'] ?? 0);
            $waiting = (int) ($row['length'] ?? 0);
            $wait = (int) round((float) ($row['wait'] ?? 0));
            $out[] = [
                'queue' => $queue,
                'env' => $env,
                'configured' => $configured,
                // null = unknown (Horizon unreachable); a queue Horizon isn't running has 0
                'running' => $live ? $running : null,
                'waiting' => $live ? $waiting : null,
                'wait_seconds' => $live ? $wait : null,
                // Jobs arrive in bursts, so some waiting is normal. What's too much differs: a sweep
                // has to run before the next one is due, and discovery has its whole interval (it
                // also reads every device at once when the loop starts).
                'behind' => $live && $waiting > 0 && match ($queue) {
                    'ping' => $wait >= $pingInterval,
                    'discover' => $wait >= $this->discoverInterval(),
                    'agent' => $wait >= self::AGENT_WAIT,
                    default => $configured !== null && $running >= $configured,
                },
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
        foreach (PollStats::POLL_KINDS as $kind) {
            $runs[$kind] = PollStats::runsByShard($kind, $shards, self::WINDOW);
        }
        ['ping' => $ping, 'poll' => $poll, 'discover' => $discover] = array_column($pools, null, 'queue');
        $pingShards = PollStats::shardCount('ping');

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
            ping: [
                'shards' => $pingShards,
                'interval' => $intervals['ping'],
                'device_ids' => Device::pollable()->whereNull('agent_id')->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                'runs' => PollStats::runsByShard('ping', $pingShards, self::WINDOW),
                'fixed_ms' => $this->sweepWaitMs(),
                'workers' => $ping['configured'],
                'running' => $ping['running'],
            ],
        );
    }

    /** The part of a ping sweep that's waiting for replies, whatever the number of devices. */
    private function sweepWaitMs(): int
    {
        $pinger = app(Pinger::class);

        return $pinger instanceof FpingRunner ? $pinger->estimatedSweepMs(0) : 0;
    }

    private function discoverInterval(): int
    {
        return max(60, $this->settings->getInt('poll.discover_interval', 600));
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
        // the devices LoopCommand discovers: those behind an agent are left to it
        $devices = Device::whereNull('agent_id')->whereIn('poll_method', PollMethod::throughputMethods())->count();

        return $devices * $ms / 1000 / $this->discoverInterval();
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
            'shards' => $shards,
            'interval_seconds' => $interval,
            'runs' => $n,
            'typical_ms' => $n > 0 ? $times[intdiv($n, 2)] : null,
            'worst_ms' => $n > 0 ? $times[$n - 1] : null,
            'skipped_last_hour' => PollStats::skipsLastHour($kind),
        ];
    }
}
