import { useEffect, useId, useMemo, useRef, useState, type KeyboardEvent, type PointerEvent } from 'react';
import { CaretDown, CaretRight } from '@phosphor-icons/react';
import { fmtDuration, fmtStamp, fmtTick } from '../../device-page/lib/format';
import { readEventsPrefs, writeEventsPrefs } from '../../device-page/lib/eventsPrefs';
import { openDevicePage } from '../../device-page/lib/location';
import type { EventRange } from '../../device-page/api/devicePage';
import { displayName } from '../../../lib/deviceName';
import { REBOOT_COLOUR } from '../../maps/components/UptimeStrip';
import { REBOOT_HINTS } from '../../maps/lib/availabilityList';
import type { DeviceType, OutageLane, OutageLaneDevices, OutageLanes as Lanes, OutageRange } from '../../../types';

/**
 * The Outages page's Lanes view: one lane per map branch or device type (the histogram's groups),
 * each bar the number of the group's devices down in that slice of the range (a quarter of a
 * histogram bar). Each lane is scaled to its own peak, so a quiet group's one outage still shows.
 * Where the histogram counts outages by when they started, lanes show how long they lasted, and
 * a cascade (a router, then everything under it) reads across the lanes at the same moment.
 *
 * Hover a slice for how many were down and which. Click a stretch to narrow the list to that group
 * while it was down, or drag across a lane for any stretch; click the picked stretch again to let
 * it go. Each stretch is also a button for the keyboard (Tab to it, Enter or Space).
 *
 * A lane's name opens it into its devices (one lane at a time): the ones with the most downtime,
 * each a thin bar split into down, parent down and maintenance, on the same time axis. A device's
 * name opens its Events tab at the nearest range; "and N more" lists the whole lane below.
 *
 * Reboots (the Reboots toggle): a dot per slice in a band along the top of each lane, bigger for
 * more, amber when no outage explains one (back within the ping interval). Hover says which;
 * clicking opens the device's Events tab when it's one device, else lists that slice. The Kind
 * view adds a "Rebooted, not seen down" lane, drawn as dots only. An opened lane's devices show
 * each reboot over their bar; a hollow dot is the last boot worked out from uptime.
 */

/** A reboot no outage explains (back within the ping interval). */
export const SILENT_REBOOT_COLOUR = '#f59e0b';

/** Down / parent down / maintenance, in the availability strips' colours (UptimeStrip). */
export const KIND_COLOURS = { down: '#f43f5e', parent: '#fbbf24', maintenance: '#38bdf8', rebooted: SILENT_REBOOT_COLOUR } as const;
const KIND_WORDS = { down: 'Down', parent: 'Parent down', maintenance: 'In maintenance' } as const;

/** The device page's Events tab range nearest to (and not shorter than) an Outages range. */
function eventRangeFor(range: OutageRange | undefined): EventRange {
    switch (range) {
        case '1h':
        case '2h':
        case '4h':
        case '6h':
            return '6h';
        case '12h':
            return '12h';
        case '24h':
            return '24h';
        case '1w':
            return '7d';
        case '2w':
        case '1mo':
            return '30d';
        default:
            return range === undefined ? '7d' : '90d';
    }
}

function openEvents(deviceId: number, range: OutageRange | undefined) {
    writeEventsPrefs({ ...readEventsPrefs(), range: eventRangeFor(range) });
    openDevicePage(deviceId, null, new URLSearchParams({ tab: 'events' }));
}

export interface LanePick {
    key: string;
    label: string;
    map_id: number | null;
    type: DeviceType | null;
    from: string; // ISO
    to: string; // ISO
}

const LANE_H = 26;
const DOT_H = 9; // the reboot band above each lane
const NEUTRAL = '#7b828c';

/** A reboot dot's radius for this many reboots in a slice. */
const dotR = (n: number, big = false) => (big ? (n > 2 ? 5.5 : n > 1 ? 4.5 : 3.5) : n > 2 ? 4 : n > 1 ? 3.25 : 2.5);

interface Run {
    i0: number;
    i1: number; // inclusive
    peak: number;
}

interface Hover {
    key: string;
    slice: number;
    left: number;
    top: number;
}

/** Contiguous slices with someone down, from a lane's sparse cells. */
function runsOf(lane: OutageLane): Run[] {
    const out: Run[] = [];
    for (const [i, n] of lane.cells) {
        const last = out[out.length - 1];
        if (last && last.i1 === i - 1) {
            last.i1 = i;
            last.peak = Math.max(last.peak, n);
        } else {
            out.push({ i0: i, i1: i, peak: n });
        }
    }
    return out;
}

/** "14:00 – 14:15" when the end is the same day as the start. */
function fmtSpan(start: number, end: number): string {
    const s = new Date(start);
    const e = new Date(end);
    return `${fmtStamp(start)} – ${s.toDateString() === e.toDateString() ? e.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : fmtStamp(end)}`;
}

export function OutageLanes({
    data,
    isLoading,
    colourOf,
    pick,
    onPick,
    openLane,
    onOpenLane,
    laneDevices,
    laneDevicesLoading,
    range,
    showReboots,
}: {
    data: Lanes | undefined;
    isLoading: boolean;
    colourOf: (key: string) => string;
    pick: LanePick | null;
    onPick: (p: LanePick | null) => void;
    openLane: string | null;
    onOpenLane: (key: string | null) => void;
    laneDevices: OutageLaneDevices | undefined;
    laneDevicesLoading: boolean;
    range: OutageRange | undefined;
    showReboots: boolean;
}) {
    const hatchId = `lanes-${useId().replace(/:/g, '')}`;
    const axisRef = useRef<HTMLDivElement>(null);
    const wrapRef = useRef<HTMLDivElement>(null);
    const [width, setWidth] = useState(0);
    const [hover, setHover] = useState<Hover | null>(null);
    const [drag, setDrag] = useState<{ key: string; a: number; b: number; band: boolean } | null>(null);

    useEffect(() => {
        const el = axisRef.current;
        if (!el) return;
        const ro = new ResizeObserver(([e]) => setWidth(Math.floor(e.contentRect.width)));
        ro.observe(el);
        return () => ro.disconnect();
    }, [data !== undefined, (data?.lanes.length ?? 0) > 0]);

    const edges = useMemo(() => (data?.edges ?? []).map((e) => Date.parse(e)), [data?.edges]);
    const slices = Math.max(0, edges.length - 1);
    const fromMs = edges[0] ?? 0;
    const toMs = edges[slices] ?? 1;
    const nowMs = data ? Date.parse(data.now) : 0;
    const xOf = (t: number) => (width * (t - fromMs)) / Math.max(1, toMs - fromMs);
    const sliceAt = (x: number) => {
        const t = fromMs + (Math.min(Math.max(x, 0), width - 0.01) / Math.max(1, width)) * (toMs - fromMs);
        let i = 0;
        while (i < slices - 1 && edges[i + 1] <= t) i++;
        return i;
    };

    const lanes = useMemo(() => (data?.lanes ?? []).filter((l) => showReboots || l.kind !== 'rebooted'), [data?.lanes, showReboots]);
    const runs = useMemo(() => new Map(lanes.map((l) => [l.key, runsOf(l)])), [lanes]);
    const counts = useMemo(() => new Map(lanes.map((l) => [l.key, new Map(l.cells.map(([i, n, ids, parent]) => [i, { n, ids, parent }]))])), [lanes]);
    const boots = useMemo(
        () => new Map(lanes.map((l) => [l.key, new Map((l.reboots ?? []).map(([i, n, silent, ids]) => [i, { n, silent, ids }]))])),
        [lanes],
    );
    // The band goes on every lane (so they line up) when anything rebooted.
    const band = showReboots && (data?.reboots?.total ?? 0) > 0 ? DOT_H : 0;
    const svgH = band + LANE_H;

    // One device: its Events tab. Several: list that slice, as clicking a stretch does.
    const onReboot = (lane: OutageLane, i: number) => {
        const cell = boots.get(lane.key)?.get(i);
        if (!cell) return;
        if (cell.ids.length === 1) openEvents(cell.ids[0], range);
        else pickSlices(lane, i, i);
    };

    const pickSlices = (lane: OutageLane, i0: number, i1: number) => {
        const from = new Date(edges[i0]).toISOString();
        const to = new Date(edges[i1 + 1]).toISOString();
        if (pick && pick.key === lane.key && pick.from === from && pick.to === to) onPick(null);
        else onPick({ key: lane.key, label: lane.label, map_id: lane.map_id, type: lane.type, from, to });
    };
    const pickRunAt = (lane: OutageLane, i: number) => {
        const run = runs.get(lane.key)?.find((r) => r.i0 <= i && i <= r.i1);
        if (run) pickSlices(lane, run.i0, run.i1);
        else if (pick) onPick(null);
    };

    const pointerSlice = (e: PointerEvent<SVGSVGElement>) => sliceAt(e.clientX - e.currentTarget.getBoundingClientRect().left);
    const onMove = (lane: OutageLane, e: PointerEvent<SVGSVGElement>) => {
        const i = pointerSlice(e);
        const box = e.currentTarget.getBoundingClientRect();
        const wrap = wrapRef.current?.getBoundingClientRect();
        setHover({ key: lane.key, slice: i, left: box.left - (wrap?.left ?? 0) + xOf(edges[i + 1] ?? toMs), top: box.top - (wrap?.top ?? 0) });
        if (drag && drag.key === lane.key && drag.b !== i) setDrag({ ...drag, b: i });
    };
    const onDown = (lane: OutageLane, e: PointerEvent<SVGSVGElement>) => {
        if (e.button !== 0) return;
        e.currentTarget.setPointerCapture(e.pointerId);
        const i = pointerSlice(e);
        // A press on a reboot dot (the band, or anywhere on the rebooted lane) is about that reboot.
        const onDot = (lane.kind === 'rebooted' || e.clientY - e.currentTarget.getBoundingClientRect().top < band) && boots.get(lane.key)?.has(i) === true;
        setDrag({ key: lane.key, a: i, b: i, band: onDot });
    };
    const onUp = (lane: OutageLane) => {
        if (!drag || drag.key !== lane.key) return;
        if (drag.a === drag.b && drag.band) onReboot(lane, drag.a);
        else if (drag.a === drag.b) pickRunAt(lane, drag.a);
        else pickSlices(lane, Math.min(drag.a, drag.b), Math.max(drag.a, drag.b));
        setDrag(null);
    };

    const spanSec = (toMs - fromMs) / 1000;
    const bars = Math.round(slices / 4);
    const xEvery = Math.max(1, Math.ceil(bars / Math.max(2, Math.floor(width / 90))));

    const hovered = hover ? lanes.find((l) => l.key === hover.key) : undefined;
    const hoverCell = hover && hovered ? counts.get(hovered.key)?.get(hover.slice) : undefined;
    const hoverBoots = hover && hovered && showReboots ? boots.get(hovered.key)?.get(hover.slice) : undefined;

    if (isLoading && !data) return <div className="h-40 animate-pulse rounded-lg bg-white/[0.03]" />;

    return (
        <div ref={wrapRef} className="relative" onMouseLeave={() => setHover(null)}>
            <svg width="0" height="0" className="absolute" aria-hidden>
                <defs>
                    <pattern id={hatchId} width="5" height="5" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
                        <rect width="5" height="5" fill={NEUTRAL} fillOpacity={0.45} />
                        <line x1="0" y1="0" x2="0" y2="5" stroke={NEUTRAL} strokeWidth="2.5" />
                    </pattern>
                </defs>
            </svg>
            {data && lanes.length === 0 ? (
                <p className="grid h-24 place-items-center text-xs text-white/40">No devices were down in this range</p>
            ) : (
                <div
                    className="grid grid-cols-[0.75rem_minmax(0,1fr)_1.75rem] items-center gap-x-2.5 gap-y-1.5 sm:grid-cols-[10rem_minmax(0,1fr)_7rem] sm:gap-x-3"
                    role="group"
                    aria-label={`Devices down over time, one lane per ${data?.group_by === 'type' ? 'device type' : data?.group_by === 'kind' ? 'kind of downtime' : 'map'}`}
                >
                    {lanes.map((lane) => {
                        const colour = lane.key === 'other' ? `url(#${hatchId})` : colourOf(lane.key);
                        const dim = pick !== null && pick.key !== lane.key;
                        const picked = pick && pick.key === lane.key ? { x0: xOf(Date.parse(pick.from)), x1: xOf(Date.parse(pick.to)) } : null;
                        const dragging = drag && drag.key === lane.key && drag.a !== drag.b ? { x0: xOf(edges[Math.min(drag.a, drag.b)]), x1: xOf(edges[Math.max(drag.a, drag.b) + 1]) } : null;
                        const rebooted = lane.kind === 'rebooted';
                        const laneBoots = showReboots ? (lane.reboots ?? []) : [];
                        const bootCount = laneBoots.reduce((n, [, k]) => n + k, 0);
                        return (
                            <div key={lane.key} className="contents">
                                <button
                                    type="button"
                                    onClick={() => onOpenLane(openLane === lane.key ? null : lane.key)}
                                    aria-expanded={openLane === lane.key}
                                    title={`${openLane === lane.key ? 'Close' : 'Show the devices in'} ${lane.label}`}
                                    className={`flex min-w-0 items-center gap-1.5 rounded text-left text-xs transition-opacity hover:text-white ${dim ? 'opacity-45' : ''}`}
                                >
                                    {openLane === lane.key ? <CaretDown className="hidden h-3 w-3 shrink-0 text-white/45 sm:block" /> : <CaretRight className="hidden h-3 w-3 shrink-0 text-white/45 sm:block" />}
                                    <span className="h-2.5 w-2.5 shrink-0 rounded-sm" style={lane.key === 'other' ? { background: `repeating-linear-gradient(45deg, ${NEUTRAL} 0 2px, ${NEUTRAL}73 2px 4px)` } : { backgroundColor: colourOf(lane.key) }} />
                                    <span className="hidden min-w-0 truncate text-white/80 sm:inline">{lane.label}</span>
                                    <span className="hidden shrink-0 tabular-nums text-white/40 sm:inline">{lane.devices}</span>
                                </button>
                                <svg
                                    width={width}
                                    height={svgH}
                                    className={`block touch-pan-y transition-opacity ${dim ? 'opacity-45' : ''} ${lane.cells.length > 0 || laneBoots.length > 0 ? 'cursor-pointer' : ''}`}
                                    role="img"
                                    aria-label={
                                        rebooted
                                            ? `${lane.label}: ${lane.devices} device${lane.devices === 1 ? '' : 's'}, ${bootCount} reboot${bootCount === 1 ? '' : 's'}`
                                            : `${lane.label}: ${lane.devices} of ${lane.size} down at some point, at most ${lane.peak} at once${bootCount > 0 ? `; ${bootCount} reboot${bootCount === 1 ? '' : 's'}` : ''}`
                                    }
                                    onPointerMove={(e) => onMove(lane, e)}
                                    onPointerDown={(e) => onDown(lane, e)}
                                    onPointerUp={() => onUp(lane)}
                                    onPointerCancel={() => setDrag(null)}
                                >
                                    <g transform={band ? `translate(0 ${band})` : undefined}>
                                    <rect width={width} height={LANE_H} rx={4} fill="rgb(var(--graph-axis))" fillOpacity={0.04} />
                                    {nowMs < toMs && <rect x={xOf(nowMs)} width={Math.max(0, width - xOf(nowMs))} height={LANE_H} fill="rgb(var(--graph-axis))" fillOpacity={0.04} />}
                                    {lane.cells.map(([i, n]) => {
                                        const x = xOf(edges[i]);
                                        const w = xOf(edges[i + 1]) - x;
                                        const h = Math.max(2, Math.round(((LANE_H - 2) * n) / Math.max(1, lane.peak)));
                                        return <rect key={i} x={x} y={LANE_H - h} width={Math.max(1, w > 3 ? w - 1 : w)} height={h} rx={w > 4 ? 1 : 0} fill={colour} />;
                                    })}
                                    {dragging && <rect x={dragging.x0} width={Math.max(1, dragging.x1 - dragging.x0)} height={LANE_H} fill="rgb(var(--graph-axis))" fillOpacity={0.15} />}
                                    {picked && (
                                        <rect x={picked.x0 + 0.75} y={0.75} width={Math.max(1, picked.x1 - picked.x0 - 1.5)} height={LANE_H - 1.5} rx={4} fill="none" stroke="currentColor" strokeWidth={1.5} className="text-white/85" />
                                    )}
                                    {/* Each stretch is a button for the keyboard; the pointer goes through to the lane. */}
                                    {(runs.get(lane.key) ?? []).map((r) => {
                                        const x = xOf(edges[r.i0]);
                                        const from = new Date(edges[r.i0]).toISOString();
                                        const isPicked = pick?.key === lane.key && pick.from === from && pick.to === new Date(edges[r.i1 + 1]).toISOString();
                                        return (
                                            <rect
                                                key={`run-${r.i0}`}
                                                x={x}
                                                width={Math.max(1, xOf(edges[r.i1 + 1]) - x)}
                                                height={LANE_H}
                                                fill="transparent"
                                                pointerEvents="none"
                                                tabIndex={0}
                                                role="button"
                                                aria-pressed={isPicked}
                                                aria-label={`${lane.label}: down ${fmtSpan(edges[r.i0], edges[r.i1 + 1])}, at most ${r.peak} at once. List them`}
                                                className="outline-none focus-visible:stroke-emerald-400/70"
                                                strokeWidth={2}
                                                onFocus={() => setHover(null)}
                                                onKeyDown={(e: KeyboardEvent<SVGRectElement>) => {
                                                    if (e.key !== 'Enter' && e.key !== ' ') return;
                                                    e.preventDefault();
                                                    pickSlices(lane, r.i0, r.i1);
                                                }}
                                            />
                                        );
                                    })}
                                    </g>
                                    {/* Reboot dots: in the band, or across the middle of the rebooted lane. Keyboard: Tab to one, Enter. */}
                                    {laneBoots.map(([i, n, silent, ids]) => {
                                        const cx = (xOf(edges[i]) + xOf(edges[i + 1])) / 2;
                                        const cy = rebooted ? band + LANE_H / 2 : band / 2;
                                        const one = ids.length === 1 ? (data?.names[ids[0]] ?? `#${ids[0]}`) : null;
                                        return (
                                            <circle
                                                key={`boot-${i}`}
                                                cx={cx}
                                                cy={cy}
                                                r={dotR(n, rebooted)}
                                                fill={silent > 0 ? SILENT_REBOOT_COLOUR : REBOOT_COLOUR}
                                                tabIndex={0}
                                                role="button"
                                                aria-label={`${lane.label}: ${n} reboot${n === 1 ? '' : 's'} ${fmtSpan(edges[i], edges[i + 1])}${silent > 0 ? `, ${silent} not seen down` : ''}. ${one ? `Open ${one}'s events` : 'List them'}`}
                                                className="outline-none focus-visible:stroke-white/80"
                                                strokeWidth={1.5}
                                                onFocus={() => setHover(null)}
                                                onKeyDown={(e: KeyboardEvent<SVGCircleElement>) => {
                                                    if (e.key !== 'Enter' && e.key !== ' ') return;
                                                    e.preventDefault();
                                                    onReboot(lane, i);
                                                }}
                                            />
                                        );
                                    })}
                                </svg>
                                <div className={`self-end text-right text-[11px] leading-tight tabular-nums text-white/40 transition-opacity ${dim ? 'opacity-45' : ''}`}>
                                    {rebooted ? (
                                        <>
                                            <span className="hidden sm:inline">
                                                {bootCount} reboot{bootCount === 1 ? '' : 's'}
                                            </span>
                                            <span className="sm:hidden">{bootCount}</span>
                                        </>
                                    ) : (
                                        <>
                                            <span className="hidden sm:inline">
                                                peak {lane.peak} of {lane.size}
                                            </span>
                                            <span className="sm:hidden">{lane.peak}</span>
                                            {bootCount > 0 && (
                                                <span className="hidden text-white/30 sm:block">
                                                    {bootCount} reboot{bootCount === 1 ? '' : 's'}
                                                </span>
                                            )}
                                        </>
                                    )}
                                </div>
                                {openLane === lane.key && (
                                    <LaneDeviceRows
                                        devices={laneDevices}
                                        isLoading={laneDevicesLoading}
                                        width={width}
                                        xOf={xOf}
                                        onDevice={(id) => openEvents(id, range)}
                                        onMore={() => pickSlices(lane, 0, slices - 1)}
                                        showReboots={showReboots}
                                    />
                                )}
                            </div>
                        );
                    })}
                    <div />
                    <div ref={axisRef} className="relative h-4">
                        {Array.from({ length: bars }, (_, b) => b)
                            .filter((b) => b % xEvery === 0)
                            .map((b) => (
                                <span
                                    key={b}
                                    className="absolute top-0.5 whitespace-nowrap text-[10px] text-white/40"
                                    style={{ left: xOf(edges[b * 4]), transform: b === 0 ? undefined : 'translateX(-50%)' }}
                                >
                                    {fmtTick(edges[b * 4], spanSec)}
                                </span>
                            ))}
                    </div>
                    <div />
                </div>
            )}

            {hover && hovered && !drag && (hovered.kind !== 'rebooted' || hoverBoots) && (
                <div
                    className="pointer-events-none absolute z-10 min-w-[11rem] max-w-[16rem] rounded-lg bg-surface/95 px-2.5 py-1.5 text-[11px] shadow-[0_8px_24px_-8px_rgba(0,0,0,0.8)] ring-1 ring-white/10"
                    style={
                        hover.left > (wrapRef.current?.clientWidth ?? 0) / 2
                            ? { right: (wrapRef.current?.clientWidth ?? 0) - hover.left + xOf(edges[hover.slice + 1]) - xOf(edges[hover.slice]) + 8, top: hover.top + svgH + 4 }
                            : { left: hover.left + 8, top: hover.top + svgH + 4 }
                    }
                >
                    <div className="mb-1 font-mono text-[10px] text-white/45">{fmtSpan(edges[hover.slice], edges[hover.slice + 1])}</div>
                    {hovered.kind === 'rebooted' ? (
                        <div className="mb-0.5 font-medium text-white/85">{hovered.label}</div>
                    ) : (
                        <div className="mb-0.5 font-medium text-white/85">
                            {hovered.label}: {hoverCell ? `${hoverCell.n} of ${hovered.size} down` : 'none down'}
                        </div>
                    )}
                    {hoverCell && hoverCell.parent > 0 && <div className="mb-0.5 text-amber-200/80">{hoverCell.parent} of them parent down</div>}
                    {hoverCell && (
                        <div className="text-white/60">
                            {hoverCell.ids.map((id) => data?.names[id] ?? `#${id}`).join(', ')}
                            {hoverCell.n > hoverCell.ids.length ? ` and ${hoverCell.n - hoverCell.ids.length} more` : ''}
                        </div>
                    )}
                    {hoverBoots && (
                        <div className={hoverCell ? 'mt-1' : ''}>
                            <div className="flex items-center gap-1.5 text-white/75">
                                <span className="h-2 w-2 shrink-0 rounded-full" style={{ backgroundColor: hoverBoots.silent > 0 ? SILENT_REBOOT_COLOUR : REBOOT_COLOUR }} />
                                {hoverBoots.n} reboot{hoverBoots.n === 1 ? '' : 's'}: {hoverBoots.ids.map((id) => data?.names[id] ?? `#${id}`).join(', ')}
                                {hoverBoots.ids.length >= 4 ? ', …' : ''}
                            </div>
                            {hoverBoots.silent > 0 && (
                                <div className="text-amber-200/80">
                                    {hoverBoots.silent === hoverBoots.n ? (hoverBoots.n === 1 ? 'Not' : 'None') : `${hoverBoots.silent} not`} seen down: back within the ping interval
                                </div>
                            )}
                            <div className="mt-1 text-[10px] text-white/35">{hoverBoots.ids.length === 1 ? 'Click the dot to open its events' : 'Click the dot to list this slice'}</div>
                        </div>
                    )}
                    {hoverCell && !hoverBoots && <div className="mt-1 text-[10px] text-white/35">Click to list this stretch, or drag to pick one</div>}
                </div>
            )}
        </div>
    );
}

/** The rows under an opened lane: each device's downtime on the lane's time axis. */
function LaneDeviceRows({
    devices,
    isLoading,
    width,
    xOf,
    onDevice,
    onMore,
    showReboots,
}: {
    devices: OutageLaneDevices | undefined;
    isLoading: boolean;
    width: number;
    xOf: (t: number) => number;
    onDevice: (id: number) => void;
    onMore: () => void;
    showReboots: boolean;
}) {
    if (!devices) {
        return isLoading ? (
            <>
                <div />
                <div className="h-3 animate-pulse rounded bg-white/[0.04]" />
                <div />
            </>
        ) : null;
    }
    const more = devices.total - devices.devices.length;
    // A row of reboot dots above the bars when any listed device rebooted.
    const dots = showReboots && devices.devices.some((d) => (d.reboots ?? []).length > 0) ? 8 : 0;
    const rowH = dots + 10;
    return (
        <>
            {devices.devices.map((d) => {
                const name = displayName(d);
                const link = (cls: string) => (
                    <button type="button" onClick={() => onDevice(d.id)} title={`Open ${name}'s events`} className={`min-w-0 truncate text-left text-[11px] text-white/65 hover:text-white hover:underline ${cls}`}>
                        {name}
                    </button>
                );
                return (
                    <div key={d.id} className="contents">
                        <div className="hidden min-w-0 pl-[1.125rem] sm:flex">{link('')}</div>
                        <div className="sm:hidden" />
                        <div className="min-w-0">
                            <div className="flex sm:hidden">{link('')}</div>
                            <svg
                                width={width}
                                height={rowH}
                                className="block"
                                role="img"
                                aria-label={`${name}: down ${fmtDuration(d.down_s)}${dots && d.reboots?.length ? `, ${d.reboots.length} reboot${d.reboots.length === 1 ? '' : 's'}` : ''}`}
                            >
                                <rect y={dots} width={width} height={10} rx={2} fill="rgb(var(--graph-axis))" fillOpacity={0.04} />
                                {d.segments.map(([s, e, kind]) => {
                                    const x = xOf(Date.parse(s));
                                    return (
                                        <rect key={`${s}-${kind}`} x={x} y={dots} width={Math.max(1.5, xOf(Date.parse(e)) - x)} height={10} rx={1} fill={KIND_COLOURS[kind]}>
                                            <title>{`${KIND_WORDS[kind]}: ${fmtStamp(Date.parse(s))} – ${fmtStamp(Date.parse(e))}`}</title>
                                        </rect>
                                    );
                                })}
                                {dots > 0 &&
                                    (d.reboots ?? []).map(([at, hint, estimated]) => {
                                        const colour = !estimated && hint === 'silent' ? SILENT_REBOOT_COLOUR : REBOOT_COLOUR;
                                        return (
                                            <circle
                                                key={at}
                                                cx={xOf(Date.parse(at))}
                                                cy={3.5}
                                                r={estimated ? 2.5 : 3}
                                                fill={estimated ? 'none' : colour}
                                                stroke={estimated ? colour : 'none'}
                                                strokeWidth={1.5}
                                                className="cursor-pointer"
                                                onClick={() => onDevice(d.id)}
                                            >
                                                <title>{`${estimated ? 'Last boot (worked out from uptime, approximate)' : 'Rebooted'}: ${fmtStamp(Date.parse(at))}${estimated ? '' : `. ${REBOOT_HINTS[hint]}`}`}</title>
                                            </circle>
                                        );
                                    })}
                            </svg>
                        </div>
                        <div className="self-end text-right text-[11px] tabular-nums text-white/40">{fmtDuration(d.down_s)}</div>
                    </div>
                );
            })}
            {more > 0 && (
                <>
                    <div className="hidden sm:block" />
                    <button type="button" onClick={onMore} className="col-span-2 text-left text-[11px] text-emerald-300/80 hover:text-emerald-200 sm:col-span-1 sm:pl-0">
                        and {more} more: list them
                    </button>
                    <div />
                </>
            )}
        </>
    );
}
