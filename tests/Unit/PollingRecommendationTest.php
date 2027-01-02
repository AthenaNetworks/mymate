<?php

namespace Tests\Unit;

use App\Services\Polling\PollDispatcher;
use App\Support\PollingRecommendation;
use PHPUnit\Framework\TestCase;

/** The values suggested for the polling env settings, worked out from measured batch times. */
class PollingRecommendationTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /**
     * Batches of a fleet whose devices each take $perDevice seconds: a full window, every 30s.
     *
     * @param  list<int>  $ids
     * @param  callable(int): float  $perDevice
     * @return array<int, list<array{int, int}>>
     */
    private function runs(array $ids, int $shards, callable $perDevice, int $window = 900): array
    {
        $seconds = [];
        foreach ($ids as $id) {
            $shard = PollDispatcher::shardOf($id, $shards);
            $seconds[$shard] = ($seconds[$shard] ?? 0) + $perDevice($id);
        }
        $out = [];
        foreach ($seconds as $shard => $s) {
            for ($t = self::NOW - $window + 10; $t <= self::NOW; $t += 30) {
                $out[$shard][] = [$t, (int) round($s * 1000)];
            }
        }

        return $out;
    }

    private function recommend(array $with): array
    {
        return PollingRecommendation::for(...[
            'now' => self::NOW,
            'startedAt' => self::NOW - 7200,
            'window' => 900,
            'shards' => 16,
            'deviceIds' => range(1, 200),
            'intervals' => ['interfaces' => 30, 'metrics' => 30],
            'runs' => [],
            'pollWorkers' => 20,
            'pollRunning' => 20,
            'discoverWorkers' => 4,
            'discoverDemand' => 1.0,
            'spareConnections' => 60,
            ...$with,
        ]);
    }

    /** @return array<string, int> env => suggested */
    private function suggested(array $result): array
    {
        return array_column($result['changes'], 'suggested', 'env');
    }

    public function test_a_light_load_needs_no_change(): void
    {
        $r = $this->recommend(['runs' => ['interfaces' => $this->runs(range(1, 200), 16, fn () => 0.3)]]);

        $this->assertSame('ok', $r['status']);
        $this->assertSame([], $r['changes']);
        $this->assertSame([], $r['notes']);
        $this->assertSame(10, $r['busy_percent']); // 200 x 0.3s = 60s every 30s: 2 of 20 workers
    }

    public function test_the_suggested_shards_follow_the_load_and_make_every_shard_fit(): void
    {
        $ids = range(1, 200);
        $suggested = [];
        foreach (['1.6' => 1.6, '2.5' => 2.5, '4.0' => 4.0] as $label => $each) {
            $r = $this->recommend(['pollWorkers' => 60, 'runs' => ['interfaces' => $this->runs($ids, 16, fn () => $each)]]);
            $n = $this->suggested($r)['MYMATE_POLL_SHARDS'];
            $suggested[$label] = $n;

            // at the suggested count the fullest shard is within the target, and a step fewer isn't enough
            $fullest = fn (int $shards): int => max(array_count_values(array_map(fn (int $id): int => PollDispatcher::shardOf($id, $shards), $ids)));
            $this->assertLessThanOrEqual(30 * PollingRecommendation::TYPICAL_SHARE, $fullest($n) * $each, $label);
            if ($n - 4 > 16) {
                $this->assertGreaterThan(30 * PollingRecommendation::TYPICAL_SHARE, $fullest($n - 4) * $each, $label);
            }
        }

        $this->assertGreaterThan(16, $suggested['1.6']);
        $this->assertGreaterThan($suggested['1.6'], $suggested['2.5']);
        $this->assertGreaterThan($suggested['2.5'], $suggested['4.0']);
    }

    public function test_the_suggested_shards_follow_the_interval(): void
    {
        $runs = ['interfaces' => $this->runs(range(1, 200), 16, fn () => 1.6)];

        $this->assertArrayHasKey('MYMATE_POLL_SHARDS', $this->suggested($this->recommend(['runs' => $runs])));
        $this->assertArrayNotHasKey('MYMATE_POLL_SHARDS', $this->suggested($this->recommend(['runs' => $runs, 'intervals' => ['interfaces' => 60, 'metrics' => 30]])));
    }

    public function test_slow_batches_count_even_when_the_typical_one_fits(): void
    {
        $runs = $this->runs(range(1, 200), 16, fn () => 0.5);
        foreach ([3, 9, 15, 21, 27] as $i) {
            $runs[4][$i][1] = 40_000;
        }
        $r = $this->recommend(['runs' => ['interfaces' => $runs]]);

        $this->assertArrayHasKey('MYMATE_POLL_SHARDS', $this->suggested($r));
        $this->assertStringContainsString('1 of 16 shards runs close to', $r['changes'][0]['reason']);
    }

    public function test_the_suggested_workers_follow_the_time_the_polls_take(): void
    {
        // 200 devices x 2 kinds x s seconds / 30s = the workers kept busy; suggested = that / 65%
        foreach ([[1.2, 16.0, 25], [1.5, 20.0, 31], [2.0, 26.67, 42]] as [$each, $demand, $workers]) {
            $runs = $this->runs(range(1, 200), 16, fn () => $each);
            $r = $this->recommend(['runs' => ['interfaces' => $runs, 'metrics' => $runs]]);

            $this->assertSame($workers, $this->suggested($r)['MYMATE_POLL_PROCESSES']);
            $this->assertSame((int) round(100 * $demand / 20), $r['busy_percent']);
        }
    }

    public function test_only_what_needs_changing_is_suggested(): void
    {
        // plenty of small shards, too few workers
        $r = $this->recommend(['shards' => 64, 'pollWorkers' => 8, 'pollRunning' => 8, 'runs' => ['interfaces' => $this->runs(range(1, 200), 64, fn () => 1.2)]]);
        $this->assertSame(['MYMATE_POLL_PROCESSES' => 13], $this->suggested($r));

        // plenty of workers, shards too big
        $r = $this->recommend(['shards' => 4, 'runs' => ['interfaces' => $this->runs(range(1, 200), 4, fn () => 0.6)]]);
        $this->assertSame(['MYMATE_POLL_SHARDS'], array_keys($this->suggested($r)));
    }

    public function test_workers_are_capped_by_the_free_database_connections(): void
    {
        $runs = $this->runs(range(1, 200), 16, fn () => 2.0);
        $load = ['shards' => 16, 'runs' => ['interfaces' => $runs, 'metrics' => $runs]]; // wants 42

        $r = $this->recommend([...$load, 'spareConnections' => 5]);
        $this->assertSame(25, $this->suggested($r)['MYMATE_POLL_PROCESSES']);
        $this->assertStringContainsString('max_connections', $r['notes'][0]);

        // workers Horizon hasn't started hold no connection yet, so they come out of the free ones
        $r = $this->recommend([...$load, 'spareConnections' => 15, 'pollRunning' => 10]);
        $this->assertSame(25, $this->suggested($r)['MYMATE_POLL_PROCESSES']);

        $r = $this->recommend([...$load, 'spareConnections' => 0]);
        $this->assertArrayNotHasKey('MYMATE_POLL_PROCESSES', $this->suggested($r));
        $this->assertNotEmpty($r['notes']);
    }

    public function test_discovery_workers_follow_the_discovery_load(): void
    {
        $runs = ['interfaces' => $this->runs(range(1, 200), 16, fn () => 0.3)];

        $this->assertSame([], $this->recommend(['runs' => $runs, 'discoverDemand' => 2.0])['changes']);
        $this->assertSame(['MYMATE_DISCOVER_PROCESSES' => 6], $this->suggested($this->recommend(['runs' => $runs, 'discoverDemand' => 3.5])));
        $this->assertSame(['MYMATE_DISCOVER_PROCESSES' => 10], $this->suggested($this->recommend(['runs' => $runs, 'discoverDemand' => 6.0])));
        $this->assertSame([], $this->recommend(['runs' => $runs, 'discoverDemand' => null])['changes']);
    }

    public function test_devices_too_slow_for_any_shard_are_called_out_instead(): void
    {
        $ids = [1];
        $r = $this->recommend(['deviceIds' => $ids, 'runs' => ['interfaces' => $this->runs($ids, 16, fn () => 25.0)]]);

        $this->assertSame([], $r['changes']);
        $this->assertStringContainsString('on their own', $r['notes'][0]);
        $this->assertSame(83, $r['slowest_percent']);
    }

    public function test_it_waits_for_a_full_window_after_a_restart_or_a_shard_change(): void
    {
        $ids = range(1, 200);
        $heavy = fn (int $window): array => ['interfaces' => $this->runs($ids, 16, fn () => 3.0, $window)];

        $r = $this->recommend(['startedAt' => self::NOW - 300, 'runs' => $heavy(900)]);
        $this->assertSame('measuring', $r['status']);
        $this->assertSame(600, $r['ready_in_seconds']);
        $this->assertSame([], $r['changes']);

        // batches under the new shard count only go back 5 minutes
        $this->assertSame('measuring', $this->recommend(['runs' => $heavy(300)])['status']);
        $this->assertSame('change', $this->recommend(['runs' => $heavy(900)])['status']);
        // a server that hasn't recorded its start yet goes by the batches
        $this->assertSame('change', $this->recommend(['startedAt' => null, 'runs' => $heavy(900)])['status']);
    }

    public function test_nothing_to_go_on(): void
    {
        $this->assertSame('no_data', $this->recommend([])['status']);
        $this->assertSame('no_data', $this->recommend(['deviceIds' => []])['status']);
    }

    /** A fleet of 2000 pinged every 5s whose sweeps take $fixed seconds plus $each per device. */
    private function ping(float $fixed, float $each, array $with = []): array
    {
        $runs = [];
        for ($t = self::NOW - 890; $t <= self::NOW; $t += 5) {
            $runs[0][] = [$t, (int) round(($fixed + 2000 * $each) * 1000)];
        }

        return $this->recommend(['ping' => [
            'shards' => 1, 'interval' => 5, 'device_ids' => range(1, 2000), 'runs' => $runs, 'fixed_ms' => (int) ($fixed * 1000),
            'workers' => 2, 'running' => 1, ...$with,
        ], 'deviceIds' => []]);
    }

    public function test_a_short_ping_sweep_needs_no_change(): void
    {
        $r = $this->ping(1.0, 0.0003);

        $this->assertSame(['ok', [], []], [$r['status'], $r['changes'], $r['notes']]);
    }

    public function test_long_ping_sweeps_are_split_allowing_for_the_waiting_part(): void
    {
        $r = $this->ping(1.0, 0.002); // 5s of 5s, 4 of them for the devices

        // at most 3s a sweep: 1s waiting leaves 2s, which is 1000 devices, so a little over 2 shards
        $this->assertSame(3, $this->suggested($r)['MYMATE_PING_SHARDS']);
        // and 3 x 1s + 4s = 7s of work every 5s is 1.4 workers, 70% of the 2
        $this->assertArrayNotHasKey('MYMATE_PING_PROCESSES', $this->suggested($r));
        $this->assertSame(3, $this->suggested($this->ping(1.0, 0.002, ['workers' => 1]))['MYMATE_PING_PROCESSES']);
    }

    public function test_sweeps_that_are_mostly_waiting_get_a_note_not_shards(): void
    {
        $r = $this->ping(4.0, 0.0001);

        $this->assertArrayNotHasKey('MYMATE_PING_SHARDS', $this->suggested($r));
        $this->assertStringContainsString('longer ping interval', $r['notes'][0]);
    }
}
