import { useMemo, useRef } from 'react';
import { ArrowCircleDown, Bell, GitCommit, Package, Power, type Icon } from '@phosphor-icons/react';
import type { DeviceAvailability, DeviceEventType, EventRange } from '../api/devicePage';
import { fmtDuration, fmtStamp } from '../lib/format';
import { PAUSED_HATCH } from '../../../lib/paused';
import { Axis, DOWN, MARKER_COLOURS, MarkerButton, TipCard, groupMarkers, useScale, useTicks, useTip, useWidth, type Group, type MarkerType, type Tip } from './eventsChart';

/**
 * The Events tab's Lanes view: one lane per event type across the range. Outages and alerts are
 * bars from start to end (an open one runs to now); config changes, upgrades and reboots are
 * markers, shaped and coloured as on the strip.
 *
 * A type switched off in the list's filter buttons keeps its lane, hatched and dimmed, so the
 * chart (and the buttons under it) don't shift while someone presses several in a row.
 *
 * Wide screens name each lane with its count; phones show just the type's icon (the same icons
 * as the event list) and a legend under the chart.
 */

const LANES: { type: DeviceEventType; label: string; icon: Icon; color: string | null }[] = [
    { type: 'outage', label: 'Outages', icon: ArrowCircleDown, color: null }, // the strip's red (DOWN)
    { type: 'alert', label: 'Alerts', icon: Bell, color: MARKER_COLOURS.alert },
    { type: 'backup', label: 'Config changes', icon: GitCommit, color: MARKER_COLOURS.backup },
    { type: 'upgrade', label: 'Upgrades', icon: Package, color: MARKER_COLOURS.upgrade },
    { type: 'reboot', label: 'Reboots', icon: Power, color: MARKER_COLOURS.reboot },
];

const PITCH = 32; // lane height (26) + gap (6)
const HATCH = 'repeating-linear-gradient(135deg, color-mix(in srgb, var(--color-white) 9%, transparent) 0 4px, transparent 4px 9px)';

function LaneIcon({ lane }: { lane: (typeof LANES)[number] }) {
    const I = lane.icon;
    return <I weight="fill" aria-hidden className={`h-4 w-4 shrink-0 ${lane.color === null ? 'text-rose-400' : ''}`} style={lane.color === null ? undefined : { color: lane.color }} />;
}

export function EventLanes({ data, range, types, deviceId }: { data: DeviceAvailability; range: EventRange; types: DeviceEventType[]; deviceId: number }) {
    const trackRef = useRef<HTMLDivElement>(null);
    const width = useWidth(trackRef);
    const trackLeft = trackRef.current?.offsetLeft ?? 0;
    const { from, to, pct } = useScale(data.from, data.to);
    const px = (t: number) => (pct(t) / 100) * width;
    const axis = useTicks(range, from, to, width);
    const tips = useTip(`${deviceId}-${range}`);

    const groups = useMemo(() => {
        const out = {} as Record<MarkerType, Group[]>;
        for (const type of ['backup', 'upgrade', 'reboot'] as MarkerType[]) {
            out[type] = width > 0 ? groupMarkers(data.markers.filter((m) => m.type === type), (t) => (pct(t) / 100) * width) : [];
        }
        return out;
    }, [data, width, pct]);

    const filtered = (t: DeviceEventType) => types.length > 0 && !types.includes(t);
    const anyFiltered = LANES.some((l) => filtered(l.type));
    const count = (t: DeviceEventType) => (t === 'outage' ? data.outages.length : t === 'alert' ? data.alerts.length : data.markers.filter((m) => m.type === t).length);

    return (
        <div>
            <div className="relative" onMouseLeave={tips.clearHover}>
                <div className="space-y-1.5">
                    {LANES.map((lane, i) => {
                        const off = filtered(lane.type);
                        const n = count(lane.type);
                        const y = i * PITCH + 30;
                        return (
                            <div key={lane.type} className="flex h-[26px] items-center gap-2.5" style={{ opacity: off ? 0.55 : 1 }}>
                                <span className="hidden w-[116px] shrink-0 items-center gap-1.5 text-[11px] text-white/70 sm:flex">
                                    <span className={`h-2 w-2 shrink-0 rounded-sm ${lane.color === null ? DOWN : ''}`} style={lane.color === null ? undefined : { backgroundColor: lane.color }} />
                                    <span className="truncate">{lane.label}</span>
                                    <span className="ml-auto font-mono tabular-nums text-white/40">{n}</span>
                                </span>
                                <span className="grid w-[18px] shrink-0 place-items-center sm:hidden" role="img" aria-label={`${lane.label}: ${n}`}>
                                    <LaneIcon lane={lane} />
                                </span>
                                <div
                                    ref={i === 0 ? trackRef : undefined}
                                    className={`relative h-[26px] min-w-0 flex-1 rounded-md ${off ? '' : 'bg-white/[0.025]'}`}
                                    style={off ? { backgroundImage: HATCH } : undefined}
                                    title={off ? `${lane.label} are filtered out of the list below` : undefined}
                                >
                                    {axis.map((k) => (
                                        <div key={k.t} className="absolute inset-y-0 w-px bg-white/[0.06]" style={{ left: `${pct(k.t)}%` }} />
                                    ))}
                                    {lane.type === 'outage' && data.paused && pct(Date.parse(data.measured_to ?? data.from)) < 100 && (
                                        <div
                                            className="absolute inset-y-1.5 right-0 rounded"
                                            style={{ left: `${pct(Date.parse(data.measured_to ?? data.from))}%`, background: PAUSED_HATCH }}
                                            title="Paused: not pinged or polled"
                                        />
                                    )}
                                    {lane.type === 'outage' &&
                                        data.outages.map((o) => {
                                            const t: Tip = { kind: 'outage', key: `o${o.id}`, x: px(Date.parse(o.start)), y, outage: o };
                                            return (
                                                <button
                                                    key={o.id}
                                                    type="button"
                                                    aria-label={`Down for ${fmtDuration(o.duration_s)}, from ${fmtStamp(Date.parse(o.started_at))}`}
                                                    onMouseEnter={() => tips.hover(t, true)}
                                                    onFocus={() => tips.hover(t, true)}
                                                    onBlur={() => tips.hover(t, false)}
                                                    onClick={() => tips.toggle(t)}
                                                    className={`absolute inset-y-1.5 rounded ${DOWN} hover:brightness-125`}
                                                    style={{ left: `${pct(Date.parse(o.start))}%`, width: `max(4px, ${pct(Date.parse(o.end)) - pct(Date.parse(o.start))}%)` }}
                                                />
                                            );
                                        })}
                                    {lane.type === 'alert' &&
                                        data.alerts.map((a) => {
                                            const t: Tip = { kind: 'alert', key: `a${a.id}`, x: px(Date.parse(a.start)), y, alert: a };
                                            return (
                                                <button
                                                    key={a.id}
                                                    type="button"
                                                    aria-label={`Alert ${a.title}, from ${fmtStamp(Date.parse(a.fired_at))}${a.open ? ', still firing' : ''}`}
                                                    onMouseEnter={() => tips.hover(t, true)}
                                                    onFocus={() => tips.hover(t, true)}
                                                    onBlur={() => tips.hover(t, false)}
                                                    onClick={() => tips.toggle(t)}
                                                    className="absolute inset-y-1.5 rounded hover:brightness-125"
                                                    style={{
                                                        left: `${pct(Date.parse(a.start))}%`,
                                                        width: `max(4px, ${pct(Date.parse(a.end)) - pct(Date.parse(a.start))}%)`,
                                                        backgroundColor: MARKER_COLOURS.alert,
                                                    }}
                                                />
                                            );
                                        })}
                                    {lane.type !== 'outage' &&
                                        lane.type !== 'alert' &&
                                        groups[lane.type as MarkerType].map((g) => {
                                            const t: Tip = { kind: 'markers', key: g.key, x: g.x, y, items: g.items };
                                            return <MarkerButton key={g.key} group={g} width={width} onHover={(on) => tips.hover(t, on)} onPick={() => tips.toggle(t)} />;
                                        })}
                                </div>
                            </div>
                        );
                    })}
                </div>
                <div className="flex gap-2.5">
                    <div className="w-[18px] shrink-0 sm:w-[116px]" />
                    <div className="min-w-0 flex-1">
                        <Axis list={axis} pct={pct} />
                    </div>
                </div>
                {tips.tip && <TipCard tip={tips.tip} width={width} offset={trackLeft} pinned={tips.pinned} onClose={tips.close} />}
            </div>

            {anyFiltered && <p className="mt-1.5 hidden text-[11px] text-white/45 sm:block">Striped lanes are filtered out of the list below.</p>}

            {/* phones: the lanes only have icons, so name them here */}
            <div className="mt-2 flex flex-wrap gap-x-3.5 gap-y-1.5 text-[11px] text-white/55 sm:hidden">
                {LANES.map((lane) => (
                    <span key={lane.type} className="inline-flex items-center gap-1.5">
                        <LaneIcon lane={lane} /> {lane.label}
                    </span>
                ))}
                {anyFiltered && (
                    <span className="inline-flex items-center gap-1.5">
                        <span className="h-2.5 w-4 rounded-sm ring-1 ring-white/10" style={{ backgroundImage: HATCH }} /> Filtered out
                    </span>
                )}
            </div>
        </div>
    );
}
