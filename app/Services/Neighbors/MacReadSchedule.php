<?php

namespace App\Services\Neighbors;

use App\Support\Settings;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * How often a device's MAC tables (bridge forwarding table and ARP cache) are read. Normally with
 * every discovery pass. Some devices answer SNMP so slowly that a few hundred MACs take 10 to 20
 * seconds, and meanwhile their polls may go unanswered. A device whose last read took longer than
 * `mymate.neighbors.slow_seconds` is read again only after `mymate.neighbors.slow_interval`. It
 * goes by the time measured, not the model, so a device that speeds up is back on every pass.
 *
 * Kept in the cache: losing it costs one early read.
 */
class MacReadSchedule
{
    public function __construct(private Settings $settings) {}

    /** Whether a scheduled pass should read this device's MAC tables. */
    public function due(int $deviceId): bool
    {
        try {
            return ! Cache::has(self::key($deviceId));
        } catch (Throwable) {
            return true;
        }
    }

    /** A complete read took this long. */
    public function completed(int $deviceId, float $seconds): void
    {
        // Half a pass early, so a pass that starts a little sooner than the last isn't one too few.
        $wait = (int) config('mymate.neighbors.slow_interval', 3600)
            - intdiv(max(60, $this->settings->getInt('poll.discover_interval', 600)), 2);
        if ($seconds <= (float) config('mymate.neighbors.slow_seconds', 5) || $wait <= 0) {
            $this->clear($deviceId);

            return;
        }
        try {
            Cache::put(self::key($deviceId), true, $wait);
        } catch (Throwable) {
            // best effort: read again next pass
        }
    }

    /** Read it on the next pass, e.g. because this read failed. */
    public function clear(int $deviceId): void
    {
        try {
            Cache::forget(self::key($deviceId));
        } catch (Throwable) {
            // best effort
        }
    }

    private static function key(int $deviceId): string
    {
        return "mymate.neighbors.slow:{$deviceId}";
    }
}
