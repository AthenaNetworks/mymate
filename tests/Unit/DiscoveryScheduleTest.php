<?php

namespace Tests\Unit;

use App\Services\Polling\DiscoverySchedule;
use PHPUnit\Framework\TestCase;

class DiscoveryScheduleTest extends TestCase
{
    /**
     * Walk the loop's ticks across one whole interval and count how often each device is due.
     *
     * @return array<int, int> device id => times due
     */
    private function walk(array $ids, int $interval, float $start, float $tick): array
    {
        $seen = array_fill_keys($ids, 0);
        for ($t = $start; $t < $start + $interval; $t += $tick) {
            foreach (DiscoverySchedule::due($ids, $interval, $t, $t + $tick) as $id) {
                $seen[$id]++;
            }
        }

        return $seen;
    }

    public function test_every_device_is_due_exactly_once_per_interval(): void
    {
        $ids = range(1, 500);

        // 5s ticks from a start that isn't on an interval boundary, so the walk wraps
        $seen = $this->walk($ids, 600, 1_766_400_123.4, 5.0);

        $this->assertSame([1], array_values(array_unique($seen)));
    }

    public function test_uneven_ticks_still_cover_every_device_once(): void
    {
        // the loop's tick is the sleep plus however long the tick's work took
        $ids = range(1, 300);
        $seen = array_fill_keys($ids, 0);
        $t = 1_766_400_000.0;
        $end = $t + 600;
        $steps = [5.2, 6.9, 5.0, 11.4, 5.1];
        for ($i = 0; $t < $end; $i++) {
            $next = min($end, $t + $steps[$i % count($steps)]);
            foreach (DiscoverySchedule::due($ids, 600, $t, $next) as $id) {
                $seen[$id]++;
            }
            $t = $next;
        }

        $this->assertSame([1], array_values(array_unique($seen)));
    }

    public function test_the_fleet_is_spread_across_the_interval_not_bunched(): void
    {
        $ids = range(1, 221);
        $perMinute = [];
        for ($m = 0; $m < 10; $m++) {
            $from = 1_766_400_000.0 + $m * 60;
            $perMinute[] = count(DiscoverySchedule::due($ids, 600, $from, $from + 60));
        }

        $this->assertSame(221, array_sum($perMinute));
        $this->assertLessThan(45, max($perMinute)); // about 22 a minute, not 221 at once
    }

    public function test_a_window_as_long_as_the_interval_covers_everyone(): void
    {
        $ids = range(1, 50);

        $this->assertCount(50, DiscoverySchedule::due($ids, 600, 1000.0, 1600.0));
        $this->assertCount(50, DiscoverySchedule::due($ids, 600, 1000.0, 5000.0));
    }

    public function test_an_empty_or_backwards_window_has_no_one_due(): void
    {
        $this->assertSame([], DiscoverySchedule::due(range(1, 50), 600, 1000.0, 1000.0));
        $this->assertSame([], DiscoverySchedule::due(range(1, 50), 600, 1000.0, 900.0));
    }

    public function test_a_device_keeps_its_slot(): void
    {
        $this->assertSame(DiscoverySchedule::offset(42, 600), DiscoverySchedule::offset(42, 600));
        $this->assertGreaterThanOrEqual(0, DiscoverySchedule::offset(42, 600));
        $this->assertLessThan(600, DiscoverySchedule::offset(42, 600));
    }
}
