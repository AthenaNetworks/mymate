import { useMemo, useRef } from 'react';
import { CaretDown, CaretRight } from '@phosphor-icons/react';
import { EVENT_RANGES, useDeviceAvailability, type DeviceAvailability, type DeviceEventType, type EventRange } from '../api/devicePage';
import { fmtDuration, fmtStamp } from '../lib/format';
import { PAUSED_HATCH, pausedSince } from '../../../lib/paused';
import type { EventsView } from '../lib/eventsPrefs';
import { EventLanes } from './EventLanes';
import { Axis, DOWN, MARKERS, MARKER_ORDER, MarkerButton, Shape, TipCard, UP, groupMarkers, useScale, useTicks, useTip, useWidth, type Tip } from './eventsChart';

/**
 * The Events tab's chart panel: the device's availability over the tab's range, drawn as a strip
 * (the default) or as lanes (EventLanes), with the uptime for the range. The range picker here
 * also drives the list below (EventsTab), so the two always cover the same stretch.
 *
 * The strip is one bar, green while the device was up and red while it was down, with markers
 * above it for alerts firing, config changes, upgrades and reboots. Plain positioned divs rather
 * than SVG: the markers are real buttons (hover on a mouse, tap on a phone, focus from the
 * keyboard), and markers that would sit on top of each other are drawn as one group whose tooltip
 * lists them all.
 *
 * A paused device is measured up to its pause; the strip hatches the time after it.
 *
 * Wide screens put the uptime to the right of the chart; phones move it under the legend.
 */

const UNMEASURED = 'bg-white/[0.06]';

function StripIcon() {
    return (
        <svg width="16" height="12" viewBox="0 0 16 12" aria-hidden className="shrink-0">
            <rect x="1" y="5" width="14" height="4" rx="1.5" fill="currentColor" />
            <rect x="4" y="1" width="2" height="2" fill="currentColor" />
            <rect x="10" y="1" width="2" height="2" fill="currentColor" />
        </svg>
    );
}

function LanesIcon() {
    return (
        <svg width="16" height="12" viewBox="0 0 16 12" aria-hidden className="shrink-0">
            <rect x="1" y="1" width="8" height="2" rx="1" fill="currentColor" />
            <rect x="4" y="5" width="11" height="2" rx="1" fill="currentColor" />
            <rect x="2" y="9" width="6" height="2" rx="1" fill="currentColor" />
        </svg>
    );
}

const pill = (on: boolean) =>
    `rounded-full px-2.5 py-0.5 text-[11px] font-medium transition-colors duration-200 ${on ? 'bg-white/10 text-white/90 ring-1 ring-white/15' : 'text-white/45 hover:text-white/75'}`;

export function AvailabilityStrip({
    deviceId,
    range,
    onRange,
    view,
    onView,
    types,
    collapsed,
    onCollapsed,
}: {
    deviceId: number;
    range: EventRange;
    onRange: (r: EventRange) => void;
    view: EventsView;
    onView: (v: EventsView) => void;
    types: DeviceEventType[]; // the list's type filter; the lanes hatch the ones it leaves out
    collapsed: boolean;
    onCollapsed: (c: boolean) => void;
}) {
    const { data, isLoading, isError } = useDeviceAvailability(deviceId, range);
    const downNow = data?.outages.some((o) => o.open) ?? false;
    const paused = data?.paused ?? false;
    const since = pausedSince(data?.paused_at);
    const uptime = data?.uptime_pct ?? null;

    return (
        <section className="rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
            <div className="flex flex-wrap items-center gap-2 px-4 py-2.5">
                <button type="button" onClick={() => onCollapsed(!collapsed)} aria-expanded={!collapsed} className="mr-auto flex items-center gap-2 text-left text-xs font-medium text-white/75 hover:text-white">
                    {collapsed ? <CaretRight className="h-3.5 w-3.5" /> : <CaretDown className="h-3.5 w-3.5" />}
                    Availability
                    <span className="font-normal text-white/40">last {range}</span>
                </button>
                <div className="flex items-center gap-0.5 rounded-full bg-white/5 p-0.5 ring-1 ring-white/10" role="group" aria-label="Chart style">
                    {(['strip', 'lanes'] as const).map((v) => (
                        <button
                            key={v}
                            type="button"
                            aria-pressed={v === view}
                            aria-label={v === 'strip' ? 'Availability strip' : 'Lanes'}
                            title={v === 'strip' ? 'Availability strip' : 'Lanes, one per event type'}
                            onClick={() => onView(v)}
                            className={`${pill(v === view)} flex items-center gap-1.5 max-sm:py-1`}
                        >
                            {v === 'strip' ? <StripIcon /> : <LanesIcon />}
                            <span className="hidden sm:inline">{v === 'strip' ? 'Strip' : 'Lanes'}</span>
                        </button>
                    ))}
                </div>
                {/* on a phone the range picker gets its own line under the title */}
                <div className="flex basis-full sm:basis-auto">
                    <div className="flex items-center gap-0.5 rounded-full bg-white/5 p-0.5 ring-1 ring-white/10" role="group" aria-label="Time range">
                        {EVENT_RANGES.map((r) => (
                            <button key={r} type="button" aria-pressed={r === range} onClick={() => onRange(r)} className={pill(r === range)}>
                                {r}
                            </button>
                        ))}
                    </div>
                </div>
            </div>

            {!collapsed && (
                <div className="px-4 pb-3.5">
                    {isLoading && !data ? (
                        <div className="h-16 animate-pulse rounded-lg bg-white/[0.03]" />
                    ) : isError || !data ? (
                        <p className="py-4 text-xs text-white/40">Couldn't load availability for this range.</p>
                    ) : (
                        <div className="grid grid-cols-1 gap-x-5 sm:grid-cols-[minmax(0,1fr)_auto]">
                            <div className="min-w-0">
                                {view === 'lanes' ? <EventLanes data={data} range={range} types={types} deviceId={deviceId} /> : <StripChart data={data} range={range} deviceId={deviceId} />}
                            </div>
                            <div className="order-last mt-3 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 border-t border-white/[0.06] pt-3 sm:order-none sm:col-start-2 sm:row-start-1 sm:mt-0 sm:block sm:self-start sm:border-0 sm:pt-5 sm:text-right">
                                <div className="flex items-baseline gap-1.5 sm:justify-end">
                                    <span className="font-mono text-xl font-medium tabular-nums text-white">{uptime === null ? '-' : uptime >= 100 ? '100%' : `${uptime.toFixed(2)}%`}</span>
                                    <span className="text-xs text-white/55">{paused && uptime !== null ? 'up until paused' : 'up'}</span>
                                </div>
                                <p className="text-[11px] text-white/45">
                                    {paused ? (
                                        <span className="font-medium text-slate-300">Paused{since ? ` since ${since}` : ''} - </span>
                                    ) : downNow ? (
                                        <span className="font-medium text-rose-300">Down now - </span>
                                    ) : null}
                                    {data.outage_count > 0 ? `${data.outage_count} ${data.outage_count === 1 ? 'outage' : 'outages'}, ${fmtDuration(data.down_s)} down` : 'No outages'}
                                </p>
                            </div>
                        </div>
                    )}
                </div>
            )}
        </section>
    );
}

/** The strip view: up / down band, markers above it, legend under it. */
function StripChart({ data, range, deviceId }: { data: DeviceAvailability; range: EventRange; deviceId: number }) {
    const trackRef = useRef<HTMLDivElement>(null);
    const width = useWidth(trackRef);
    const { from, to, pct } = useScale(data.from, data.to);
    const px = (t: number) => (pct(t) / 100) * width;
    const axis = useTicks(range, from, to, width);
    const tips = useTip(`${deviceId}-${range}`);
    const groups = useMemo(() => (width > 0 ? groupMarkers(data.markers, (t) => (pct(t) / 100) * width) : []), [data, width, pct]);
    const measuredPct = pct(Date.parse(data.measured_from));
    const stopPct = data.paused ? pct(Date.parse(data.measured_to ?? data.from)) : 100; // where measuring stopped
    const TIP_Y = 52; // under the strip, over its axis

    return (
        <div>
            <div className="relative" onMouseLeave={tips.clearHover}>
                {/* markers */}
                <div className="relative mb-1.5 h-[18px]">
                    {groups.map((g) => {
                        const t: Tip = { kind: 'markers', key: g.key, x: g.x, y: TIP_Y, items: g.items };
                        return <MarkerButton key={g.key} group={g} width={width} onHover={(on) => tips.hover(t, on)} onPick={() => tips.toggle(t)} />;
                    })}
                </div>

                {/* the strip */}
                <div ref={trackRef} className={`relative h-6 overflow-hidden rounded-md ${UNMEASURED}`}>
                    <div className={`absolute inset-y-0 ${UP}`} style={{ left: `${measuredPct}%`, right: `${100 - Math.max(measuredPct, stopPct)}%` }} />
                    {data.paused && stopPct < 100 && (
                        <div
                            className="absolute inset-y-0 right-0"
                            style={{ left: `${stopPct}%`, background: PAUSED_HATCH }}
                            title={`Paused${pausedSince(data.paused_at) ? ` since ${pausedSince(data.paused_at)}` : ''}: not pinged or polled`}
                        />
                    )}
                    {data.outages.map((o) => {
                        const t: Tip = { kind: 'outage', key: `o${o.id}`, x: px(Date.parse(o.start)), y: TIP_Y, outage: o };
                        return (
                            <button
                                key={o.id}
                                type="button"
                                aria-label={`Down for ${fmtDuration(o.duration_s)}, from ${fmtStamp(Date.parse(o.started_at))}`}
                                onMouseEnter={() => tips.hover(t, true)}
                                onFocus={() => tips.hover(t, true)}
                                onBlur={() => tips.hover(t, false)}
                                onClick={() => tips.toggle(t)}
                                className={`absolute inset-y-0 ${DOWN} hover:brightness-125`}
                                style={{ left: `${pct(Date.parse(o.start))}%`, width: `max(3px, ${pct(Date.parse(o.end)) - pct(Date.parse(o.start))}%)` }}
                            />
                        );
                    })}
                </div>

                <Axis list={axis} pct={pct} />

                {tips.tip && <TipCard tip={tips.tip} width={width} pinned={tips.pinned} onClose={tips.close} />}
            </div>

            <div className="mt-2 flex flex-wrap gap-x-4 gap-y-1.5 text-[11px] text-white/55">
                <span className="inline-flex items-center gap-1.5">
                    <span className={`h-2 w-3.5 rounded-sm ${UP}`} /> Up
                </span>
                <span className="inline-flex items-center gap-1.5">
                    <span className={`h-2 w-3.5 rounded-sm ${DOWN}`} /> Down
                </span>
                {data.paused && stopPct < 100 && (
                    <span className="inline-flex items-center gap-1.5">
                        <span className="h-2 w-3.5 rounded-sm ring-1 ring-white/10" style={{ background: PAUSED_HATCH }} /> Paused
                    </span>
                )}
                {measuredPct > 0 && (
                    <span className="inline-flex items-center gap-1.5">
                        <span className={`h-2 w-3.5 rounded-sm ${UNMEASURED} ring-1 ring-white/10`} /> Not monitored yet
                    </span>
                )}
                {MARKER_ORDER.map((type) => (
                    <span key={type} className="inline-flex items-center gap-1.5">
                        <Shape type={type} /> {MARKERS[type].label}
                    </span>
                ))}
            </div>
        </div>
    );
}
