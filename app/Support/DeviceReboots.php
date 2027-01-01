<?php

namespace App\Support;

use App\Models\Device;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reboots for the availability views (the map report, the Outages charts). They come from uptime
 * polling (device_reboots: uptime went backwards), so a device that's only pinged has none.
 *
 * Each gets a hint saying what it most likely was:
 *  - maintenance: inside a maintenance window covering the device (planned);
 *  - outage: during one of its outages or up to AFTER_OUTAGE_S after one ended (likely power);
 *  - silent: no outage near it, so it came back within the ping interval and was never seen down.
 *
 * When the poller didn't catch the latest reboot, the boot worked out from the last uptime reading
 * can be added (lastBoot): its time is approximate, so it's only drawn, never counted.
 * Times are unix seconds.
 */
final class DeviceReboots
{
    public const MAINTENANCE = 'maintenance';

    public const OUTAGE = 'outage';

    public const SILENT = 'silent';

    /** A reboot this soon after an outage ended still belongs to it (uptime is read every few minutes). */
    public const AFTER_OUTAGE_S = 600;

    /** A boot worked out from uptime within this of a recorded reboot is the same boot. */
    public const SAME_BOOT_S = 300;

    /**
     * Reboots the poller caught in [from, to], oldest first, per device.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, list<array{ts: int, previous_uptime_s: int|null, estimated: bool}>>
     */
    public static function recorded(array $deviceIds, int $from, int $to): array
    {
        $out = [];
        foreach (array_chunk($deviceIds, 1000) as $chunk) {
            $rows = DB::table('device_reboots')
                ->whereIn('device_id', $chunk)
                ->whereBetween('booted_at', [CarbonImmutable::createFromTimestamp($from, 'UTC'), CarbonImmutable::createFromTimestamp($to, 'UTC')])
                ->orderBy('booted_at')
                ->get(['device_id', 'booted_at', 'previous_uptime_s']);
            foreach ($rows as $r) {
                $out[(int) $r->device_id][] = [
                    'ts' => CarbonImmutable::parse($r->booted_at, 'UTC')->getTimestamp(),
                    'previous_uptime_s' => $r->previous_uptime_s !== null ? (int) $r->previous_uptime_s : null,
                    'estimated' => false,
                ];
            }
        }

        return $out;
    }

    /**
     * Recorded reboots in [from, to] with their hints, per device, oldest first. Hints read every
     * outage of the device (whatever filters a page has) and its maintenance windows.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, list<array{ts: int, hint: string}>>
     */
    public static function hinted(array $deviceIds, int $from, int $to, int $now): array
    {
        $recorded = self::recorded($deviceIds, $from, $to);
        if ($recorded === []) {
            return [];
        }
        $ids = array_keys($recorded);
        // An outage that ended just before the window can still explain a reboot early in it.
        $outages = OutageKinds::outageSpans($ids, $from - self::AFTER_OUTAGE_S, $to, $now);
        $maintenance = OutageKinds::maintenance($ids, $from, $to);

        $out = [];
        foreach ($recorded as $id => $boots) {
            foreach ($boots as $b) {
                $out[$id][] = ['ts' => $b['ts'], 'hint' => self::hint($b['ts'], $maintenance[$id] ?? [], $outages[$id] ?? [])];
            }
        }

        return $out;
    }

    /**
     * The current boot worked out from the device's last uptime reading, when it's in [from, to]
     * and isn't one of the recorded reboots (the same boot, give or take the poll interval).
     *
     * @param  list<array{ts: int}>  $recorded
     * @return array{ts: int, previous_uptime_s: null, estimated: true}|null
     */
    public static function lastBoot(Device $d, array $recorded, int $from, int $to): ?array
    {
        if ($d->uptime_seconds === null || $d->uptime_at === null) {
            return null;
        }
        $booted = CarbonImmutable::instance($d->uptime_at)->getTimestamp() - (int) $d->uptime_seconds;
        if ($booted < $from || $booted > $to) {
            return null;
        }
        foreach ($recorded as $r) {
            if (abs($r['ts'] - $booted) <= self::SAME_BOOT_S) {
                return null;
            }
        }

        return ['ts' => $booted, 'previous_uptime_s' => null, 'estimated' => true];
    }

    /**
     * What a reboot at $t most likely was (see the class doc).
     *
     * @param  list<array{0: int, 1: int}>  $maint
     * @param  list<array{0: int, 1: int}>  $outages
     */
    public static function hint(int $t, array $maint, array $outages): string
    {
        foreach ($maint as [$s, $e]) {
            if ($t >= $s && $t < $e) {
                return self::MAINTENANCE;
            }
        }
        foreach ($outages as [$s, $e]) {
            if ($t >= $s && $t <= $e + self::AFTER_OUTAGE_S) {
                return self::OUTAGE;
            }
        }

        return self::SILENT;
    }
}
