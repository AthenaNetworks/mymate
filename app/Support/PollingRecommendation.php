<?php

namespace App\Support;

use App\Services\Polling\PollDispatcher;

/**
 * Works out, from the measured polling load, whether MYMATE_POLL_SHARDS, MYMATE_POLL_PROCESSES,
 * MYMATE_DISCOVER_PROCESSES, MYMATE_PING_SHARDS or MYMATE_PING_PROCESSES need raising and to what. Figures in, advice out: PollingLoad gathers
 * them. Every suggested value is computed from the measurements; the constants are only the
 * targets it aims for.
 *
 *  - Shards: a shard polls its devices one after another, so its batch has to fit in the interval.
 *    Each device's share of its shard's batch time is known, so the devices are laid out over larger
 *    shard counts, with the hash the dispatcher uses, until every shard fits.
 *  - Workers: batch time per interval, added up over the shards, is how many workers the polling
 *    keeps busy. It hardly changes with the shard count (the same devices are read either way).
 *  - Ping sweeps: a shard is one fping, which has to be done before the next is due. Part of it is
 *    waiting for devices that don't answer, which more shards don't shorten; the rest follows the
 *    number of devices.
 *  - Each worker holds a database connection, so workers are capped at what Postgres has room for.
 *
 * It only ever suggests raising a value, and not until a full window has been measured since the
 * loop started: the discovery of every device at start-up isn't the normal load.
 */
final class PollingRecommendation
{
    /** A shard's typical batch should take no more than this share of the interval... */
    public const TYPICAL_SHARE = 0.6;

    /** ...and its slow ones (95th percentile) no more than this. */
    public const SLOW_SHARE = 0.9;

    /** Workers are short above this share busy, and the suggestion brings them down to the target. */
    public const BUSY_HIGH = 0.75;

    public const BUSY_TARGET = 0.65;

    /** Suggested shard counts go up in steps, so the advice doesn't change with every refresh. */
    private const SHARD_STEP = 4;

    private const MAX_SHARDS = 256;

    private const MAX_PING_SHARDS = 64;

    private const KIND_LABEL = ['interfaces' => 'interface polls', 'metrics' => 'device metric polls'];

    /**
     * @param  list<int>  $deviceIds  the polled devices
     * @param  array<string, int>  $intervals  batch kind => seconds
     * @param  array<string, array<int, list<array{int, int}>>>  $runs  kind => shard => [unix time, ms]
     * @param  float|null  $discoverDemand  workers discovery keeps busy; null = not known
     * @param  int|null  $spareConnections  database connections free for more workers; null = not known
     * @param  array{shards: int, interval: int, device_ids: list<int>, runs: array<int, list<array{int, int}>>, fixed_ms: int, workers: int|null, running: int|null}|null  $ping
     * @return array{status: string, ready_in_seconds: int|null, busy_percent: int|null, slowest_percent: int|null, changes: list<array{env: string, current: int, suggested: int, reason: string}>, notes: list<string>}
     */
    public static function for(
        int $now,
        ?int $startedAt,
        int $window,
        int $shards,
        array $deviceIds,
        array $intervals,
        array $runs,
        ?int $pollWorkers,
        ?int $pollRunning,
        ?int $discoverWorkers,
        ?float $discoverDemand,
        ?int $spareConnections,
        ?array $ping = null,
    ): array {
        $runs = array_filter(array_map(fn (array $byShard): array => array_filter($byShard), $runs));

        $pingRuns = $ping !== null && $ping['device_ids'] !== [] ? array_filter($ping['runs']) : [];

        $since = [$startedAt ?? 0];
        foreach ($runs as $kind => $byShard) {
            // A shard's first batch comes up to an interval (and its own run time) into the window.
            $since[] = min(array_map(fn (array $r): int => $r[0][0], $byShard)) - 2 * $intervals[$kind];
        }
        if ($pingRuns !== []) {
            $since[] = min(array_map(fn (array $r): int => $r[0][0], $pingRuns)) - 2 * $ping['interval'];
        }
        $readyIn = max($since) + $window - $now;
        if (($deviceIds !== [] || $pingRuns !== []) && $readyIn > 0) {
            return self::result('measuring', readyIn: $readyIn);
        }
        if ($deviceIds === [] ? $pingRuns === [] : $runs === []) {
            return self::result('no_data');
        }

        $changes = [];
        $notes = [];

        // Ping first: it finds the outages, so it gets the free connections before the others do.
        if ($pingRuns !== []) {
            [$pingChanges, $pingNotes, $used] = self::ping($ping, $pingRuns, $spareConnections);
            array_push($changes, ...$pingChanges);
            array_push($notes, ...$pingNotes);
            $spareConnections = $spareConnections === null ? null : max(0, $spareConnections - $used);
        }
        if ($deviceIds === []) {
            return self::result($changes !== [] ? 'change' : 'ok', changes: $changes, notes: array_values(array_unique($notes)));
        }

        [$change, $note, $slowest] = self::shards($shards, $deviceIds, $intervals, $runs);
        $changes[] = $change;
        $notes[] = $note;

        $demand = 0.0;
        foreach ($runs as $kind => $byShard) {
            foreach ($byShard as $shardRuns) {
                $ms = array_column($shardRuns, 1);
                $demand += array_sum($ms) / count($ms) / 1000 / $intervals[$kind];
            }
        }
        [$change, $note, $used] = self::workers('MYMATE_POLL_PROCESSES', 'Polling', $demand, $pollWorkers, $pollRunning, $spareConnections);
        $changes[] = $change;
        $notes[] = $note;

        if ($discoverDemand !== null) {
            $left = $spareConnections === null ? null : max(0, $spareConnections - $used);
            [$change, $note] = self::workers('MYMATE_DISCOVER_PROCESSES', 'Discovery', $discoverDemand, $discoverWorkers, $discoverWorkers, $left);
            $changes[] = $change;
            $notes[] = $note;
        }

        $changes = array_values(array_filter($changes));

        return self::result(
            $changes !== [] ? 'change' : 'ok',
            busy: $pollWorkers ? (int) round(100 * $demand / $pollWorkers) : null,
            slowest: $slowest,
            changes: $changes,
            notes: array_values(array_unique(array_filter($notes))),
        );
    }

    /**
     * @param  array{shards: int, interval: int, device_ids: list<int>, fixed_ms: int, workers: int|null, running: int|null}  $ping
     * @param  array<int, list<array{int, int}>>  $runs
     * @return array{list<array{env: string, current: int, suggested: int, reason: string}>, list<string>, int}
     */
    private static function ping(array $ping, array $runs, ?int $spare): array
    {
        ['shards' => $shards, 'interval' => $interval, 'device_ids' => $ids] = $ping;
        $counts = self::perShard($ids, $shards);

        // The waiting part is an estimate, so it's never taken as more than the fastest sweep.
        $fixed = min($ping['fixed_ms'], ...array_map(fn (array $r): int => min(array_column($r, 1)), array_values($runs))) / 1000;

        $mid = $slow = $midEach = $slowEach = $demand = 0.0;
        foreach ($runs as $shard => $shardRuns) {
            if (! isset($counts[$shard])) {
                continue; // its devices have gone since
            }
            $ms = array_column($shardRuns, 1);
            sort($ms);
            $shardMid = $ms[intdiv(count($ms), 2)] / 1000;
            $shardSlow = $ms[(int) ceil(0.95 * count($ms)) - 1] / 1000;
            $mid = max($mid, $shardMid);
            $slow = max($slow, $shardSlow);
            $midEach = max($midEach, max(0, $shardMid - $fixed) / $counts[$shard]);
            $slowEach = max($slowEach, max(0, $shardSlow - $fixed) / $counts[$shard]);
            $demand += array_sum($ms) / count($ms) / 1000 / $interval;
        }

        $changes = [];
        $notes = [];
        if ($mid > self::TYPICAL_SHARE * $interval || $slow > self::SLOW_SHARE * $interval) {
            $suggested = null;
            for ($n = $shards + 1; $n <= self::MAX_PING_SHARDS; $n++) {
                $most = max(self::perShard($ids, $n));
                if ($fixed + $midEach * $most <= self::TYPICAL_SHARE * $interval && $fixed + $slowEach * $most <= self::SLOW_SHARE * $interval) {
                    $suggested = $n;
                    break;
                }
            }
            if ($suggested === null) {
                $notes[] = sprintf('Ping sweeps take %ss of their %ds, mostly waiting for devices that don\'t answer, which more shards can\'t help. Use a longer ping interval, or a shorter MYMATE_PING_TIMEOUT_MS.', self::number($slow), $interval);
            } else {
                $after = $fixed + $midEach * max(self::perShard($ids, $suggested));
                $changes[] = [
                    'env' => 'MYMATE_PING_SHARDS', 'current' => $shards, 'suggested' => $suggested,
                    'reason' => sprintf(
                        'A ping sweep typically takes %ss of its %ds, and %ss when slow. Split over %d, each should typically take about %ss.',
                        self::number($mid), $interval, self::number($slow), $suggested, self::number($after),
                    ),
                ];
                // The waiting part is there in every shard, so splitting takes more worker time.
                $demand = max($demand, array_sum(array_map(fn (int $c): float => $fixed + $midEach * $c, self::perShard($ids, $suggested))) / $interval);
            }
        }

        [$change, $note, $used] = self::workers('MYMATE_PING_PROCESSES', 'Pinging', $demand, $ping['workers'], $ping['running'], $spare);

        return [array_values(array_filter([...$changes, $change])), array_values(array_filter([...$notes, $note])), $used];
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, int> shard => devices, for the shards that have any
     */
    private static function perShard(array $ids, int $shards): array
    {
        return array_count_values(array_map(fn (int $id): int => PollDispatcher::shardOf($id, $shards), $ids));
    }

    /** One decimal, and none when it's whole. */
    private static function number(float $n): string
    {
        return rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');
    }

    /**
     * @param  list<int>  $deviceIds
     * @param  array<string, int>  $intervals
     * @param  array<string, array<int, list<array{int, int}>>>  $runs
     * @return array{array{env: string, current: int, suggested: int, reason: string}|null, string|null, int}
     */
    private static function shards(int $shards, array $deviceIds, array $intervals, array $runs): array
    {
        $members = [];
        foreach ($deviceIds as $id) {
            $members[PollDispatcher::shardOf($id, $shards)][] = $id;
        }

        // Shares are of the interval. "load" is 1 when a shard is right at its limit, typical or slow
        // batches, whichever is nearer.
        $load = [];
        $typical = [];
        $worst = null;
        $slowest = 0;
        $over = [];
        $alone = 0;
        foreach ($runs as $kind => $byShard) {
            foreach ($byShard as $shard => $shardRuns) {
                if (! isset($members[$shard])) {
                    continue; // its devices have gone since
                }
                $ms = array_column($shardRuns, 1);
                sort($ms);
                $mid = $ms[intdiv(count($ms), 2)] / 1000 / $intervals[$kind];
                $slow = $ms[(int) ceil(0.95 * count($ms)) - 1] / 1000 / $intervals[$kind];
                $shardLoad = max($mid / self::TYPICAL_SHARE, $slow / self::SLOW_SHARE);
                $slowest = max($slowest, (int) round(100 * $mid));
                $n = count($members[$shard]);
                if ($shardLoad / $n > 1) {
                    $alone++; // too slow however few devices share the shard

                    continue;
                }
                if ($shardLoad > 1) {
                    $over[$shard] = true;
                }
                if ($worst === null || $shardLoad > $worst['load']) {
                    $worst = ['load' => $shardLoad, 'kind' => $kind, 'mid' => $mid, 'slow' => $slow];
                }
                foreach ($members[$shard] as $id) {
                    $load[$kind][$id] = $shardLoad / $n;
                    $typical[$kind][$id] = $mid / $n;
                }
            }
        }

        $note = $alone > 0
            ? 'Some devices take most of the interval on their own, which more shards can\'t help. Look for devices that answer SNMP slowly or not at all.'
            : null;
        if ($over === []) {
            return [null, $note, $slowest];
        }

        $suggested = null;
        for ($n = (intdiv($shards, self::SHARD_STEP) + 1) * self::SHARD_STEP; $n <= self::MAX_SHARDS; $n += self::SHARD_STEP) {
            if (self::fullest($load, $n) <= 1) {
                $suggested = $n;
                break;
            }
        }
        if ($suggested === null) {
            return [null, 'Some shards don\'t fit their interval at any shard count. A longer polling interval would help.', $slowest];
        }

        $interval = $intervals[$worst['kind']];
        $reason = sprintf(
            '%d of %d shards %s close to or over the interval. The fullest\'s %s typically take %ds of their %ds, and %ds when slow. With %d shards, the fullest should typically take about %ds.',
            count($over), $shards, count($over) === 1 ? 'runs' : 'run',
            self::KIND_LABEL[$worst['kind']] ?? $worst['kind'],
            round($worst['mid'] * $interval), $interval, round($worst['slow'] * $interval),
            $suggested, max(1, round(self::fullest([$worst['kind'] => $typical[$worst['kind']] ?? []], $suggested) * $interval)),
        );

        return [['env' => 'MYMATE_POLL_SHARDS', 'current' => $shards, 'suggested' => $suggested, 'reason' => $reason], $note, $slowest];
    }

    /**
     * The fullest shard, of any kind, if the devices were spread over $shards.
     *
     * @param  array<string, array<int, float>>  $perDevice  kind => device id => share
     */
    private static function fullest(array $perDevice, int $shards): float
    {
        $max = 0.0;
        foreach ($perDevice as $devices) {
            $sum = [];
            foreach ($devices as $id => $share) {
                $shard = PollDispatcher::shardOf($id, $shards);
                $sum[$shard] = ($sum[$shard] ?? 0.0) + $share;
            }
            $max = max($max, ...array_values($sum ?: [0.0]));
        }

        return $max;
    }

    /**
     * @return array{array{env: string, current: int, suggested: int, reason: string}|null, string|null, int} the
     *                                                                                                        change, a note, and the connections it uses up
     */
    private static function workers(string $env, string $what, float $demand, ?int $limit, ?int $running, ?int $spare): array
    {
        if (! $limit || $demand / $limit <= self::BUSY_HIGH) {
            return [null, null, 0];
        }

        $wanted = (int) ceil($demand / self::BUSY_TARGET);
        // Workers already running hold their connection; ones Horizon hasn't started yet don't.
        $room = $spare === null ? $wanted : max($limit, ($running ?? $limit) + $spare);
        $suggested = min($wanted, $room);
        $note = $suggested < $wanted
            ? sprintf('%s needs about %d workers, but the database only has connections free for %d. Raise Postgres\'s max_connections first.', $what, $wanted, $suggested)
            : null;
        if ($suggested <= $limit) {
            return [null, $note, 0];
        }

        return [[
            'env' => $env,
            'current' => $limit,
            'suggested' => $suggested,
            'reason' => sprintf(
                '%s needs about %s workers\' worth of time, %d%% of the %d it has. %d would bring that to %d%%.',
                $what, self::number($demand), round(100 * $demand / $limit), $limit,
                $suggested, round(100 * $demand / $suggested),
            ),
        ], $note, max(0, $suggested - ($running ?? $limit))];
    }

    /**
     * @param  list<array{env: string, current: int, suggested: int, reason: string}>  $changes
     * @param  list<string>  $notes
     * @return array{status: string, ready_in_seconds: int|null, busy_percent: int|null, slowest_percent: int|null, changes: list<array{env: string, current: int, suggested: int, reason: string}>, notes: list<string>}
     */
    private static function result(string $status, ?int $readyIn = null, ?int $busy = null, ?int $slowest = null, array $changes = [], array $notes = []): array
    {
        return [
            'status' => $status,
            'ready_in_seconds' => $readyIn,
            'busy_percent' => $busy,
            'slowest_percent' => $slowest,
            'changes' => $changes,
            'notes' => $notes,
        ];
    }
}
