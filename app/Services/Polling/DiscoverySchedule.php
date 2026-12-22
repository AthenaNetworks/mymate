<?php

namespace App\Services\Polling;

/**
 * Spreads interface re-discovery across the discover interval. Each device gets its own fixed
 * slot inside the interval (from its id), and the loop asks, each tick, which devices' slots fell
 * inside the time since the last tick. Every device is still re-discovered once per interval, but
 * a fleet of 221 on a 600s interval is about 22 a minute rather than all 221 in one tick. All at
 * once, the discovery jobs and the neighbour reads they queue held every 30s poll back for a
 * minute or two, every interval.
 *
 * Slots are unix time modulo the interval, so they don't move when the loop restarts. Changing the
 * interval moves them, which at worst discovers a device twice, or skips it for one interval.
 */
final class DiscoverySchedule
{
    /** A device's slot: seconds into each interval. */
    public static function offset(int $deviceId, int $interval): int
    {
        return crc32("discover:{$deviceId}") % max(1, $interval);
    }

    /**
     * Whether a device's slot fell in the window ($from, $to], in unix seconds. A window as long as
     * the interval or longer (the loop stalled) covers every slot.
     */
    public static function dueBetween(int $deviceId, int $interval, float $from, float $to): bool
    {
        $interval = max(1, $interval);
        if ($to <= $from) {
            return false;
        }
        if ($to - $from >= $interval) {
            return true;
        }

        $offset = self::offset($deviceId, $interval);
        $a = fmod($from, $interval);
        $b = fmod($to, $interval);

        // the window may wrap past the end of the interval
        return $a <= $b
            ? $offset > $a && $offset <= $b
            : $offset > $a || $offset <= $b;
    }

    /**
     * The devices due in ($from, $to].
     *
     * @param  iterable<int>  $deviceIds
     * @return list<int>
     */
    public static function due(iterable $deviceIds, int $interval, float $from, float $to): array
    {
        $due = [];
        foreach ($deviceIds as $id) {
            if (self::dueBetween((int) $id, $interval, $from, $to)) {
                $due[] = (int) $id;
            }
        }

        return $due;
    }
}
