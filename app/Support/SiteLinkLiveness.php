<?php

namespace App\Support;

use App\Enums\DeviceStatus;
use App\Models\NetworkInterface;
use App\Models\SiteLink;
use App\Services\Polling\RateCalculator;
use Illuminate\Support\Carbon;

/**
 * Derives a site link's live state from what the pollers already wrote on its two interfaces
 * (oper status, throughput, error rates) and the state of the routers at each end (GitHub #94).
 *
 * Deliberately read-time and side-effect free: it is computed on every read. Nothing in this
 * class writes, and nothing treats a missing sample as healthy. Load the link with
 * SiteLink::livenessRelations() first.
 */
class SiteLinkLiveness
{
    public const UP = 'up';

    public const DEGRADED = 'degraded';

    public const DOWN = 'down';

    public const UNKNOWN = 'unknown';

    /**
     * @return array{state:string, reason:string, bps_ab:?int, bps_ba:?int, util_ab:?float,
     *               util_ba:?float, util:?float, capacity_ab_mbps:?int, capacity_ba_mbps:?int,
     *               sampled_at:?string}
     */
    public static function evaluate(SiteLink $link, ?Carbon $now = null): array
    {
        $now ??= now();
        $a = $link->aEnd();
        $b = $link->bEnd();
        $capAb = $link->effCapacityAbMbps();
        $capBa = $link->effCapacityBaMbps();

        if ($a === null && $b === null) {
            // No bound ends: the pair is still real topology, but nothing about it is measurable.
            return ['state' => self::UNKNOWN, 'reason' => 'unbound']
                + self::numbers(null, null, $capAb, $capBa, null);
        }

        // A router that is down takes its end with it, whatever the last counters said.
        if (self::deviceDown($a) || self::deviceDown($b)) {
            return ['state' => self::DOWN, 'reason' => 'device_down']
                + self::numbers($a, $b, $capAb, $capBa, self::latestSample($a, $b));
        }

        if (($a !== null && $a->oper_status === 'down') || ($b !== null && $b->oper_status === 'down')) {
            return ['state' => self::DOWN, 'reason' => 'oper_down']
                + self::numbers($a, $b, $capAb, $capBa, self::latestSample($a, $b));
        }

        // A sample only counts while it is fresh. A backhaul whose poller stopped is `unknown`,
        // not `up` - the whole point is that a stale line must never read green.
        $sampledAt = self::latestSample($a, $b);

        if ($sampledAt === null || $sampledAt->diffInSeconds($now, true) > self::staleAfterSeconds()) {
            return ['state' => self::UNKNOWN, 'reason' => 'no_data']
                + self::numbers($a, $b, $capAb, $capBa, $sampledAt);
        }

        $live = self::numbers($a, $b, $capAb, $capBa, $sampledAt);
        $degradedUtil = (float) config('mymate.site_links.liveness.degraded_util', 85);
        $errorRate = (float) config('mymate.site_links.liveness.degraded_errors_per_s', 5);
        $errors = max(array_map(
            static fn (?float $v): float => $v ?? 0.0,
            [$a?->errors_in, $a?->errors_out, $b?->errors_in, $b?->errors_out],
        ));

        if ($live['util'] !== null && $live['util'] >= $degradedUtil) {
            return ['state' => self::DEGRADED, 'reason' => 'saturated'] + $live;
        }

        if ($errors >= $errorRate) {
            return ['state' => self::DEGRADED, 'reason' => 'errors'] + $live;
        }

        return ['state' => self::UP, 'reason' => 'ok'] + $live;
    }

    /**
     * Throughput and utilisation per direction. A->B is traffic leaving A (`bps_out`), which is
     * also what B sees arriving (`bps_in`); taking the busier of the two is robust to one end not
     * reporting. Mirrors the client-side rule in `edgeData.ts` so the map and the API agree.
     *
     * @return array{bps_ab:?int, bps_ba:?int, util_ab:?float, util_ba:?float, util:?float,
     *               capacity_ab_mbps:?int, capacity_ba_mbps:?int, sampled_at:?string}
     */
    private static function numbers(?NetworkInterface $a, ?NetworkInterface $b, ?int $capAb, ?int $capBa, ?Carbon $sampledAt): array
    {
        $abBps = self::maxOrNull([$a?->bps_out, $b?->bps_in]);
        $baBps = self::maxOrNull([$b?->bps_out, $a?->bps_in]);

        $utilAb = self::utilPercent($abBps, $capAb);
        $utilBa = self::utilPercent($baBps, $capBa);
        $util = self::maxOrNull([$utilAb, $utilBa]);

        return [
            'bps_ab' => $abBps !== null ? (int) $abBps : null,
            'bps_ba' => $baBps !== null ? (int) $baBps : null,
            'util_ab' => $utilAb,
            'util_ba' => $utilBa,
            'util' => $util,
            'capacity_ab_mbps' => $capAb,
            'capacity_ba_mbps' => $capBa,
            'sampled_at' => $sampledAt?->toIso8601String(),
        ];
    }

    /**
     * Seconds without a fresh sample before a link reads `unknown`. At least the poll's
     * counter_stale_window plus one interval: a device that only refreshes its counters every
     * 20-30s legitimately goes that long between samples, and must not flicker to unknown.
     */
    public static function staleAfterSeconds(): int
    {
        $interval = max(1, (int) config('mymate.poll.interval', 12));

        return max(
            $interval * max(1, (int) config('mymate.site_links.liveness.stale_after', 3)),
            (int) config('mymate.poll.counter_stale_window', 60) + $interval,
        );
    }

    /**
     * The row with everything that comes from the bound interfaces nulled out, for a restricted
     * operator who can't see the device at one of the bound ends.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function withheld(array $row): array
    {
        foreach (['a_interface_id', 'b_interface_id', 'state', 'reason', 'bps_ab', 'bps_ba', 'util_ab', 'util_ba',
            'util', 'capacity_ab_mbps', 'capacity_ba_mbps', 'sampled_at'] as $key) {
            $row[$key] = null;
        }

        return $row;
    }

    /** Utilisation % of a capacity in Mbps, to 3 places (the formula is RateCalculator's). */
    public static function utilPercent(int|float|null $bps, ?int $capacityMbps): ?float
    {
        $util = (new RateCalculator)->utilPercent($bps !== null ? (float) $bps : null, $capacityMbps);

        return $util !== null ? round($util, 3) : null;
    }

    private static function deviceDown(?NetworkInterface $interface): bool
    {
        $status = $interface?->device?->status;

        return $status === DeviceStatus::Down || $status === 'down';
    }

    private static function latestSample(?NetworkInterface $a, ?NetworkInterface $b): ?Carbon
    {
        $times = array_filter([$a?->last_ts, $b?->last_ts]);

        return $times === [] ? null : max($times);
    }

    /**
     * The largest non-null value, or null when there is none.
     *
     * @param  array<int, float|int|null>  $values
     */
    public static function maxOrNull(array $values): int|float|null
    {
        $nums = array_filter($values, static fn ($v): bool => $v !== null);
        if ($nums === []) {
            return null;
        }

        return max($nums);
    }
}
