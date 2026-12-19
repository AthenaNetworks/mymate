import { useEffect, useMemo, useState, type RefObject } from 'react';
import { X } from '@phosphor-icons/react';
import type { AvailabilityAlert, AvailabilityMarker, AvailabilityOutage, EventRange } from '../api/devicePage';
import { fmtDuration, fmtStamp } from '../lib/format';

// Pieces the Events tab's two chart styles share (AvailabilityStrip and EventLanes): the event
// colours and marker shapes, the time axis, grouping markers that would overlap, and the tooltip.

export type MarkerType = AvailabilityMarker['type'];

// Event-type colours: the house categorical palette (OutageHistogram's PALETTE, validated for
// CVD separation and contrast on the dark and light surfaces), one fixed slot per type. The event
// list's icons use them too, so a marker and its row match.
export const MARKER_COLOURS: Record<MarkerType, string> = { alert: '#c98500', backup: '#3987e5', upgrade: '#d55181', reboot: '#199e70' };

export const MARKERS: Record<MarkerType, { label: string; color: string; shape: string; w: number }> = {
    alert: { label: 'Alert fired', color: MARKER_COLOURS.alert, shape: 'rounded-[1px]', w: 4 },
    backup: { label: 'Config changes', color: MARKER_COLOURS.backup, shape: 'rotate-45 rounded-[1px]', w: 10 },
    upgrade: { label: 'Upgrades', color: MARKER_COLOURS.upgrade, shape: 'rounded-[2px]', w: 10 },
    reboot: { label: 'Reboots', color: MARKER_COLOURS.reboot, shape: 'rounded-full', w: 10 },
};
export const MARKER_ORDER: MarkerType[] = ['alert', 'backup', 'upgrade', 'reboot'];

export const UP = 'bg-emerald-500/55';
export const DOWN = 'bg-rose-500';

export function Shape({ type, className = '' }: { type: MarkerType; className?: string }) {
    const m = MARKERS[type];
    return <span aria-hidden className={`block h-2.5 ${m.shape} ${className}`} style={{ width: m.w, backgroundColor: m.color }} />;
}

/** The range's place on screen: from/to as ms, and a 0-100 position for an instant. */
export function useScale(fromIso: string | undefined, toIso: string | undefined) {
    return useMemo(() => {
        const from = fromIso ? Date.parse(fromIso) : 0;
        const to = toIso ? Date.parse(toIso) : 1;
        const span = Math.max(1, to - from);
        const pct = (t: number) => Math.min(100, Math.max(0, ((t - from) / span) * 100));
        return { from, to, pct };
    }, [fromIso, toIso]);
}

/** An element's width in px, kept current as it resizes. */
export function useWidth(ref: RefObject<HTMLElement | null>, deps: unknown[] = []): number {
    const [width, setWidth] = useState(0);
    useEffect(() => {
        const el = ref.current;
        if (!el) return;
        const ro = new ResizeObserver(() => setWidth(el.clientWidth));
        ro.observe(el);
        setWidth(el.clientWidth);
        return () => ro.disconnect();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, deps);
    return width;
}

/** Tick spacing per range: [step, unit]. Days are counted on the viewer's clock. */
const TICKS: Record<EventRange, [number, 'h' | 'd']> = { '6h': [1, 'h'], '12h': [2, 'h'], '24h': [4, 'h'], '7d': [1, 'd'], '30d': [5, 'd'], '90d': [14, 'd'] };

function ticks(range: EventRange, from: number, to: number): { t: number; label: string }[] {
    const [step, unit] = TICKS[range];
    const out: { t: number; label: string }[] = [];
    const d = new Date(from);
    d.setMinutes(0, 0, 0);
    if (unit === 'd') d.setHours(0);
    while (d.getTime() <= to && out.length < 40) {
        const t = d.getTime();
        const ok = unit === 'h' ? d.getHours() % step === 0 : Math.round(t / 86_400_000 - d.getTimezoneOffset() / 1440) % step === 0;
        if (t >= from && ok) {
            out.push({
                t,
                label: unit === 'h' ? d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : d.toLocaleDateString([], { month: 'short', day: 'numeric' }),
            });
        }
        if (unit === 'h') d.setHours(d.getHours() + 1);
        else d.setDate(d.getDate() + 1);
    }
    return out;
}

/** The axis ticks for a range, thinned (every other one, repeatedly) until they fit `width`. */
export function useTicks(range: EventRange, from: number, to: number, width: number) {
    return useMemo(() => {
        let list = ticks(range, from, to);
        while (list.length > 2 && width > 0 && width / list.length < 56) list = list.filter((_, i) => i % 2 === 0);
        return list;
    }, [range, from, to, width]);
}

export function Axis({ list, pct }: { list: { t: number; label: string }[]; pct: (t: number) => number }) {
    return (
        <div className="relative h-[18px]">
            {list.map((k) => {
                const x = pct(k.t);
                return (
                    <span key={k.t} className="absolute top-1 whitespace-nowrap text-[10px] text-white/45" style={{ left: `${x}%`, transform: `translateX(${x > 94 ? '-100%' : x < 4 ? '0' : '-50%'})` }}>
                        {k.label}
                    </span>
                );
            })}
        </div>
    );
}

const GROUP_PX = 12; // markers closer than this share one group

export interface Group {
    key: string;
    x: number; // px from the track's left edge
    types: MarkerType[];
    items: AvailabilityMarker[];
}

/** Markers (oldest first) into groups of ones that would overlap at this width. */
export function groupMarkers(markers: AvailabilityMarker[], px: (t: number) => number): Group[] {
    const out: Group[] = [];
    for (const m of markers) {
        const x = px(Date.parse(m.at));
        const last = out[out.length - 1];
        if (last && x - last.x < GROUP_PX) {
            last.items.push(m);
            if (!last.types.includes(m.type)) last.types.push(m.type);
        } else {
            out.push({ key: m.id, x, types: [m.type], items: [m] });
        }
    }
    return out;
}

/** One marker group as a button: up to three shapes side by side, and how many it holds. */
export function MarkerButton({ group, width, onHover, onPick }: { group: Group; width: number; onHover: (on: boolean) => void; onPick: () => void }) {
    const shapes = group.types.slice(0, 3);
    const groupW = shapes.length * 12 + (group.types.length > 3 ? 14 : 0);
    const left = Math.min(Math.max(0, group.x - 5), Math.max(0, width - groupW));
    return (
        <button
            type="button"
            aria-label={group.items.map((m) => m.title).join('; ')}
            onMouseEnter={() => onHover(true)}
            onFocus={() => onHover(true)}
            onBlur={() => onHover(false)}
            onClick={onPick}
            className="absolute top-1/2 flex h-[26px] -translate-y-1/2 items-center gap-0.5 px-0.5"
            style={{ left: left - 2 }}
        >
            {shapes.map((type) => (
                <span key={type} className="grid w-[11px] place-items-center">
                    <Shape type={type} className="ring-2 ring-[var(--color-surface)]" />
                </span>
            ))}
            {group.types.length > 3 && <span className="text-[9px] text-white/50">+{group.types.length - 3}</span>}
            {group.items.length > 1 && group.types.length <= 3 && <span className="ml-0.5 text-[9px] tabular-nums text-white/45">{group.items.length}</span>}
        </button>
    );
}

export type Tip =
    | { kind: 'markers'; key: string; x: number; y: number; items: AvailabilityMarker[] }
    | { kind: 'outage'; key: string; x: number; y: number; outage: AvailabilityOutage }
    | { kind: 'alert'; key: string; x: number; y: number; alert: AvailabilityAlert };

/** Hover shows a tooltip; a click or tap pins it (again to unpin). A new range or device clears it. */
export function useTip(resetKey: string) {
    const [hover, setHover] = useState<Tip | null>(null);
    const [pinned, setPinned] = useState<Tip | null>(null);
    useEffect(() => {
        setHover(null);
        setPinned(null);
    }, [resetKey]);
    return {
        tip: pinned ?? hover,
        pinned: pinned !== null,
        hover: (t: Tip, on: boolean) => setHover((h) => (on ? t : h?.key === t.key ? null : h)),
        clearHover: () => setHover(null),
        toggle: (t: Tip) => setPinned((p) => (p?.key === t.key ? null : t)),
        close: () => setPinned(null),
    };
}

const TIP_W = 248;

/** The tooltip card. `x` is from the track's left edge, `offset` the track's left within the card's parent. */
export function TipCard({ tip, width, offset = 0, pinned, onClose }: { tip: Tip; width: number; offset?: number; pinned: boolean; onClose: () => void }) {
    const w = Math.min(TIP_W, Math.max(160, width));
    const left = offset + Math.min(Math.max(0, tip.x - 16), Math.max(0, width - w));
    const MAX = 6;
    return (
        <div
            role="tooltip"
            className="absolute z-10 rounded-xl bg-[var(--color-surface-2)] px-3 py-2 text-[11px] leading-relaxed text-white/85 shadow-lg ring-1 ring-white/15"
            style={{ left, top: tip.y, width: w }}
        >
            {pinned && (
                <button type="button" onClick={onClose} aria-label="Close" className="absolute right-1.5 top-1.5 rounded p-0.5 text-white/45 hover:text-white/80">
                    <X className="h-3 w-3" />
                </button>
            )}
            {tip.kind === 'outage' ? (
                <>
                    <p className="pr-4 font-semibold">{tip.outage.open ? `Down for ${fmtDuration(tip.outage.duration_s)} so far` : `Down for ${fmtDuration(tip.outage.duration_s)}`}</p>
                    <p className="font-mono text-white/55">
                        {fmtStamp(Date.parse(tip.outage.started_at))}
                        {tip.outage.until_paused ? ' - until paused' : tip.outage.ended_at ? ` - ${fmtStamp(Date.parse(tip.outage.ended_at))}` : ' - still down'}
                    </p>
                    {tip.outage.cause && <p className="text-white/55">{tip.outage.cause}</p>}
                </>
            ) : tip.kind === 'alert' ? (
                <>
                    <p className="pr-4 font-semibold">
                        Alert: {tip.alert.title}
                        <span className="font-normal text-white/55">
                            {' '}
                            {tip.alert.open ? 'still firing' : `for ${fmtDuration(Math.max(0, (Date.parse(tip.alert.resolved_at ?? tip.alert.end) - Date.parse(tip.alert.fired_at)) / 1000))}`}
                        </span>
                    </p>
                    <p className="font-mono text-white/55">
                        {fmtStamp(Date.parse(tip.alert.fired_at))}
                        {tip.alert.resolved_at ? ` - ${fmtStamp(Date.parse(tip.alert.resolved_at))}` : ' - now'}
                    </p>
                    {tip.alert.message && <p className="truncate text-white/55" title={tip.alert.message}>{tip.alert.message}</p>}
                </>
            ) : (
                <ul className="space-y-1.5 pr-4">
                    {tip.items.slice(0, MAX).map((m) => (
                        <li key={m.id} className="flex gap-2">
                            <span className="mt-1 grid w-2.5 shrink-0 place-items-center">
                                <Shape type={m.type} />
                            </span>
                            <span className="min-w-0">
                                <span className="block">{m.title}</span>
                                <span className="block font-mono text-white/50">{fmtStamp(Date.parse(m.at))}</span>
                                {m.detail && <span className="block truncate text-white/50" title={m.detail}>{m.detail}</span>}
                            </span>
                        </li>
                    ))}
                    {tip.items.length > MAX && <li className="text-white/50">and {tip.items.length - MAX} more in the list below</li>}
                </ul>
            )}
        </div>
    );
}
