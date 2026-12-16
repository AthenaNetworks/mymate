import type { CSSProperties, MouseEvent } from 'react';
import { MARKER_COLOURS } from '../../device-page/components/eventsChart';
import type { MapAvailabilityDevice, MapAvailabilityOutage, MapAvailabilityReboot } from '../api/mapAvailability';

// One device's strip in the map availability report: green while up, rose while down, amber while
// its parent was down too, sky blue in maintenance (not counted), and grey before it was measured
// (added later, or outages past the retention period). One SVG per row, drawn from the server's
// fixed-size buckets, with only the buckets that weren't all up sent - so a big map stays cheap.

export const STRIP_COLOURS = {
    up: 'fill-emerald-500/55',
    down: 'fill-rose-500',
    parent: 'fill-amber-400',
    maintenance: 'fill-sky-400',
    unmeasured: 'fill-white/[0.08]',
};

export const LEGEND: { key: keyof typeof STRIP_COLOURS; label: string; swatch: string }[] = [
    { key: 'up', label: 'Up', swatch: 'bg-emerald-500/55' },
    { key: 'down', label: 'Down', swatch: 'bg-rose-500' },
    { key: 'parent', label: 'Parent down', swatch: 'bg-amber-400' },
    { key: 'maintenance', label: 'Maintenance (not counted)', swatch: 'bg-sky-400' },
    { key: 'unmeasured', label: 'Not measured', swatch: 'bg-white/[0.08]' },
];

const MIN = 0.5; // a sliver of a bucket still shows, at half a bucket wide

/** The outage under a moment, if any. */
export function outageAt(d: MapAvailabilityDevice, t: number, now: number): MapAvailabilityOutage | null {
    for (let i = d.outages.length - 1; i >= 0; i--) {
        const o = d.outages[i];
        const start = Date.parse(o.started_at);
        const end = o.ended_at ? Date.parse(o.ended_at) : now;
        if (t >= start && t < end) return o;
    }
    return null;
}

export function UptimeStrip({
    device,
    from,
    to,
    buckets,
    height = 16,
    onHover,
}: {
    device: MapAvailabilityDevice;
    from: number;
    to: number;
    buckets: number;
    height?: number;
    onHover?: (outage: MapAvailabilityOutage | null, e: MouseEvent) => void;
}) {
    const span = Math.max(1, to - from);
    const measured = Math.min(buckets, Math.max(0, ((Date.parse(device.measured_from) - from) / span) * buckets));

    const onMove = onHover
        ? (e: MouseEvent<SVGSVGElement>) => {
              const box = e.currentTarget.getBoundingClientRect();
              const t = from + ((e.clientX - box.left) / Math.max(1, box.width)) * span;
              onHover(outageAt(device, t, to), e);
          }
        : undefined;

    return (
        <svg
            viewBox={`0 0 ${buckets} 1`}
            preserveAspectRatio="none"
            className="block w-full overflow-hidden rounded-[3px]"
            style={{ height }}
            aria-hidden
            onMouseMove={onMove}
            onMouseLeave={onHover ? (e) => onHover(null, e) : undefined}
        >
            {!device.monitored ? (
                <rect x={0} y={0} width={buckets} height={1} className={STRIP_COLOURS.unmeasured} />
            ) : (
                <>
                    <rect x={0} y={0} width={buckets} height={1} className={STRIP_COLOURS.up} />
                    {measured > 0 && <rect x={0} y={0} width={measured} height={1} className={STRIP_COLOURS.unmeasured} />}
                    {device.buckets.map(([i, down, parent, maint]) => {
                        let x = i;
                        const parts: [number, string][] = [
                            [down, STRIP_COLOURS.down],
                            [parent, STRIP_COLOURS.parent],
                            [maint, STRIP_COLOURS.maintenance],
                        ];
                        return parts.map(([share, cls], k) => {
                            if (share <= 0) return null;
                            const w = Math.min(1, Math.max(MIN, share));
                            const rect = <rect key={`${i}-${k}`} x={Math.min(x, i + 1 - w)} y={0} width={w} height={1} className={cls} />;
                            x += share;
                            return rect;
                        });
                    })}
                </>
            )}
        </svg>
    );
}

/** The reboot colour, the same as the Events tab's reboot markers. */
export const REBOOT_COLOUR = MARKER_COLOURS.reboot;

/**
 * A reboot dot: solid when the poller caught it, hollow for the last boot worked out from uptime.
 * Both wear a ring in the page's surface colour, so they stand out on any strip colour.
 */
export function RebootDot({ estimated, className = '', style }: { estimated: boolean; className?: string; style?: CSSProperties }) {
    return (
        <span
            aria-hidden
            className={`block h-2 w-2 rounded-full ${className}`}
            style={
                estimated
                    ? { backgroundColor: 'var(--color-surface)', boxShadow: `inset 0 0 0 2px ${REBOOT_COLOUR}, 0 0 0 2px var(--color-surface)`, ...style }
                    : { backgroundColor: REBOOT_COLOUR, boxShadow: '0 0 0 2px var(--color-surface)', ...style }
            }
        />
    );
}

/**
 * A device's reboot dots, drawn along the top edge of its strip, where the Availability page's map
 * lanes draw theirs, so every row on both pages reads the same (the ring keeps a green dot visible
 * on the green up colour). Put it beside the strip inside a `relative` box the
 * strip's height. Only the dots take the mouse, so hovering the rest still reaches the strip; hover shows
 * what each one was (mouse only; a phone lists them in the sheet).
 */
export function RebootLane({
    device,
    from,
    to,
    onHover,
}: {
    device: MapAvailabilityDevice;
    from: number;
    to: number;
    onHover?: (reboot: MapAvailabilityReboot | null, e: MouseEvent) => void;
}) {
    const span = Math.max(1, to - from);
    return (
        <span className="pointer-events-none absolute inset-0">
            {device.reboots.map((r) => {
                const x = Math.min(100, Math.max(0, ((Date.parse(r.at) - from) / span) * 100));
                return (
                    <span
                        key={`${r.at}-${r.estimated}`}
                        className="pointer-events-auto absolute top-[3px] -ml-1 p-0"
                        style={{ left: `${x}%` }}
                        onMouseEnter={onHover ? (e) => onHover(r, e) : undefined}
                        onMouseLeave={onHover ? (e) => onHover(null, e) : undefined}
                    >
                        <RebootDot estimated={r.estimated} />
                    </span>
                );
            })}
        </span>
    );
}
