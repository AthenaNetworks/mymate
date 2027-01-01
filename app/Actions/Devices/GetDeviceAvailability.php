<?php

namespace App\Actions\Devices;

use App\Models\AlertEvent;
use App\Models\Device;
use App\Models\Outage;
use App\Support\DeviceEventRange;
use Carbon\CarbonImmutable;

/**
 * The availability strip on the device page's Events tab: over one range (DeviceEventRange,
 * ending now) when the device was down, what share of the time it was up, and the moments worth
 * marking above the strip - alerts firing, config changes, upgrades and reboots.
 *
 * Uptime is measured from the later of the range's start and when the device was added, so a
 * device added yesterday isn't charged for the days before it existed (`measured_from`; the
 * strip greys out the part before it). An outage still open counts as down up to now.
 *
 * A paused device (Device::displaysAsPaused) is measured only up to when it was paused
 * (`measured_to`; the strip hatches the rest): an outage running then stops counting there and
 * says `until_paused`, and nothing is open. Paused before the range, or before `paused_at` was
 * recorded, nothing is measured (uptime null).
 *
 * Markers come from GetDeviceEvents, so they follow its rules: config changes only when backups
 * are on and the viewer may see them, and the same per-source caps.
 *
 * Alerts also come as spans (fired -> resolved, or up to now while still firing) for the tab's
 * Lanes view, which draws each alert as a bar where the strip only marks when it fired.
 */
class GetDeviceAvailability
{
    /** Marker types, and the kinds of each that aren't worth a marker. */
    private const MARKER_TYPES = ['alert', 'backup', 'upgrade', 'reboot'];

    private const NOT_MARKED = ['alert' => ['resolved'], 'upgrade' => ['up_to_date']];

    /** The most alert spans one range returns (newest kept), like GetDeviceEvents' per-source cap. */
    private const ALERT_CAP = 500;

    public function __construct(private readonly GetDeviceEvents $events) {}

    /** @return array<string, mixed> */
    public function __invoke(Device $device, string $range, bool $withBackups, ?CarbonImmutable $now = null): array
    {
        [$from, $to] = DeviceEventRange::window($range, $now);
        $added = $device->created_at !== null ? CarbonImmutable::instance($device->created_at)->utc() : null;
        $measuredFrom = $added !== null && $added->greaterThan($from) ? $added : $from;
        if ($measuredFrom->greaterThan($to)) {
            $measuredFrom = $to;
        }
        $paused = $device->displaysAsPaused();
        $pausedAt = $paused && $device->paused_at !== null ? CarbonImmutable::instance($device->paused_at)->utc() : null;
        // Where measuring stops: now, or the pause (the start, when that isn't known).
        $measuredTo = ! $paused ? $to : ($pausedAt === null ? $measuredFrom : $pausedAt->max($measuredFrom)->min($to));

        $outages = Outage::where('device_id', $device->id)
            ->where('started_at', '<=', $to)
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $from))
            ->orderBy('started_at')
            ->get();

        $spans = [];
        foreach ($outages as $o) {
            $start = CarbonImmutable::instance($o->started_at)->utc();
            $end = $o->ended_at !== null ? CarbonImmutable::instance($o->ended_at)->utc() : null;
            $cut = $paused && ($end === null || $end->greaterThan($measuredTo));
            if ($cut && $pausedAt !== null && $start->greaterThanOrEqualTo($pausedAt)) {
                continue; // after the pause: not measured
            }
            $stop = $cut ? ($pausedAt ?? $to)->max($start) : ($end ?? $to);
            $spans[] = [
                'id' => $o->id,
                'start' => self::iso($start->max($from)),
                'end' => self::iso($stop->min($to)->max($from)),
                'started_at' => self::iso($start),
                'ended_at' => $end !== null ? self::iso($end) : null,
                'open' => $end === null && ! $cut,
                'until_paused' => $cut,
                'duration_s' => (int) $start->diffInSeconds($stop, true),
                'cause' => $o->cause,
            ];
        }

        $measured = (int) $measuredFrom->diffInSeconds($measuredTo, true);
        $down = $this->downSeconds($spans, $measuredFrom, $measuredTo);

        $markers = [];
        foreach ($this->events->all($device, self::MARKER_TYPES, $withBackups, $from, $to) as $e) {
            if (! in_array($e['kind'], self::NOT_MARKED[$e['type']] ?? [], true)) {
                $markers[] = array_intersect_key($e, array_flip(['id', 'type', 'kind', 'at', 'title', 'detail']));
            }
        }

        $alerts = AlertEvent::with('policy:id,name')
            ->where(fn ($q) => $q->where('dedupe_key', "device:{$device->id}")->orWhere('dedupe_key', 'like', "device:{$device->id}:%"))
            ->where('status', '!=', 'pending')
            ->whereNotNull('fired_at')
            ->where('fired_at', '<=', $to)
            ->where(fn ($q) => $q->whereNull('resolved_at')->orWhere('resolved_at', '>=', $from))
            ->latest('fired_at')->limit(self::ALERT_CAP)->get()
            ->reverse();
        $alertSpans = [];
        foreach ($alerts as $a) {
            $fired = CarbonImmutable::instance($a->fired_at)->utc();
            $resolved = $a->resolved_at !== null ? CarbonImmutable::instance($a->resolved_at)->utc() : null;
            $alertSpans[] = [
                'id' => $a->id,
                'start' => self::iso($fired->max($from)),
                'end' => self::iso(($resolved ?? $to)->min($to)),
                'fired_at' => self::iso($fired),
                'resolved_at' => $resolved !== null ? self::iso($resolved) : null,
                'open' => $resolved === null,
                'title' => $a->policy?->name ?? 'Alert',
                'message' => $a->message,
            ];
        }

        return [
            'range' => array_key_exists($range, DeviceEventRange::RANGES) ? $range : DeviceEventRange::DEFAULT,
            'from' => self::iso($from),
            'to' => self::iso($to),
            'measured_from' => self::iso($measuredFrom),
            'measured_to' => self::iso($measuredTo),
            'paused' => $paused,
            'paused_at' => $pausedAt !== null ? self::iso($pausedAt) : null,
            'uptime_pct' => $measured > 0 ? round(100 * max(0, $measured - $down) / $measured, 2) : null,
            'down_s' => $down,
            'outage_count' => count($spans),
            'outages' => $spans,
            'alerts' => array_values($alertSpans), // oldest first
            'markers' => array_reverse($markers), // oldest first, the order they're drawn in
        ];
    }

    /**
     * Seconds down inside [$from, $to], counting overlapping outages once.
     *
     * @param  list<array{start: string, end: string}>  $spans  sorted by start
     */
    private function downSeconds(array $spans, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $total = 0;
        $reach = $from->getTimestamp(); // everything before this is already counted
        foreach ($spans as $s) {
            $start = max(CarbonImmutable::parse($s['start'])->getTimestamp(), $reach);
            $end = min(CarbonImmutable::parse($s['end'])->getTimestamp(), $to->getTimestamp());
            if ($end > $start) {
                $total += $end - $start;
                $reach = $end;
            }
        }

        return $total;
    }

    private static function iso(CarbonImmutable $t): string
    {
        return $t->utc()->toIso8601ZuluString();
    }
}
