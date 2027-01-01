import { memo, useEffect, useId, useMemo, useRef, useState } from 'react';
import { ArrowElbowDownRight, CaretDown, CaretRight } from '@phosphor-icons/react';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { StatusDot } from '../../../components/StatusDot';
import { parseUtc } from '../../../lib/parseUtc';
import { useInView } from '../../device-page/components/HistoryGraph';
import { fmtStamp, fmtTick, fmtValue } from '../../device-page/lib/format';
import { devicePageHref } from '../../device-page/lib/location';
import { setHoverTime, useHoverTime } from '../../device-page/lib/hoverSync';
import { deviceQuery } from '../lib/deviceQuery';
import type { GraphRange } from '../../device-page/lib/range';
import { useSmokeHistory } from '../api/smokeshow';
import { rowName, type SmokeRow } from '../lib/rows';
import { LOSS_BANDS, SMOKE_METRICS, buildSmoke, smokePoints, type SmokeData } from '../lib/smoke';
import { smokePaths } from '../lib/smokePaths';
import { OpenLink } from './OpenLink';

const H = 34;
const MARKS = { column: 3, block: 2, blockH: 4 };
const axis = (a: number) => `rgb(var(--graph-axis) / ${a})`;
const COLS = 'grid grid-cols-[minmax(0,1fr)_7.5rem] items-center gap-x-3 sm:grid-cols-[minmax(11rem,17rem)_minmax(8rem,1fr)_7.5rem]';

/** Opens only a device and what's behind it. */
export type OnlyLink = { href: string; open: () => void } | null;

/** Where a row sits and what can be done with it: its place under its parent, its name, and "only this". */
export function RowName({ row, href, onName, nameTitle, expanded, onFold, onOnly }: { row: SmokeRow; /** The device's page, for a new tab; a plain click runs onName. */ href: string; onName: () => void; nameTitle: string; expanded?: boolean; onFold: () => void; onOnly: OnlyLink }) {
    const d = row.device;
    const name = rowName(row);
    return (
        <div className="flex min-w-0 items-center gap-2 text-[13px]" style={{ paddingLeft: `calc(${row.depth} * var(--smoke-indent, 18px))` }}>
            {row.depth > 0 && <span aria-hidden className="-ml-3 h-3 w-2 shrink-0 -translate-y-1.5 rounded-bl border-b border-l border-white/25" />}
            <DeviceTypeBadge type={d.device_type} className="h-5 w-8" />
            {row.group ? (
                <button type="button" onClick={onFold} aria-expanded={row.open} className="flex min-w-0 items-center gap-1.5 text-left font-semibold text-white/90 hover:text-emerald-300 max-sm:min-h-9">
                    <span className="truncate">{name}</span>
                    {row.open ? <CaretDown weight="bold" className="h-3 w-3 shrink-0" /> : <CaretRight weight="bold" className="h-3 w-3 shrink-0" />}
                </button>
            ) : (
                <OpenLink href={href} onOpen={onName} title={nameTitle} aria-expanded={expanded} className="min-w-0 truncate font-semibold text-white/90 hover:text-emerald-300 max-sm:leading-9">
                    {name}
                </OpenLink>
            )}
            {d.paused ? <StatusDot status={d.status} paused pausedAt={d.paused_at} /> : d.status === 'down' && <span className="shrink-0 text-[11px] text-rose-300">down</span>}
            {onOnly && (
                <OpenLink href={onOnly.href} onOpen={onOnly.open} title="Only this and what's behind it" aria-label={`Only ${name} and what's behind it`} className="grid h-7 w-7 shrink-0 place-items-center rounded-lg text-white/40 hover:bg-white/5 hover:text-white/85 max-sm:h-9 max-sm:w-9">
                    <ArrowElbowDownRight weight="bold" className="h-3.5 w-3.5" />
                </OpenLink>
            )}
        </div>
    );
}

/** The strips' heading: the time along the top, and the moment the mouse is over. */
export function StripHeader({ range }: { range: GraphRange }) {
    const t = useHoverTime();
    const span = range.to - range.from;
    return (
        <div className={`${COLS} text-[11px] text-white/45 max-sm:hidden`}>
            <span className="font-semibold">Device</span>
            <span className="flex justify-between tabular-nums">
                {t !== null ? <span className="text-white/75">{fmtStamp(t)}</span> : Array.from({ length: 5 }, (_, i) => <span key={i}>{fmtTick((range.from + (span * i) / 4) * 1000, span)}</span>)}
            </span>
            <span className="grid grid-cols-[4.25rem_1fr] gap-2 text-right font-semibold">
                <span>Median</span>
                <span>Loss</span>
            </span>
        </div>
    );
}

/** A device's smoke graph in one thin line, on its own scale, for seeing a whole site at once. */
export function SmokeStrip({
    row,
    range,
    top,
    lossColumns,
    onTop,
    expanded,
    onExpand,
    onFold,
    onOnly,
}: {
    row: SmokeRow;
    range: GraphRange;
    top: number | null;
    lossColumns: boolean;
    onTop: (key: string, top: number | null) => void;
    expanded: boolean;
    onExpand: () => void;
    onFold: () => void;
    onOnly: OnlyLink;
}) {
    const [ref, inView] = useInView<HTMLDivElement>();
    const span = range.to - range.from;
    const ids = (row.group ?? [row.device]).map((d) => d.id);
    const { data: history, isError, isPlaceholderData } = useSmokeHistory(ids, { family: 'ping', metrics: SMOKE_METRICS, from: range.from, to: range.to, points: smokePoints(span) }, inView, range.live);
    const smoke = useMemo(() => (history ? buildSmoke(history, (Date.parse(history.to) - Date.parse(history.from)) / 1000) : null), [history]);
    const old = isPlaceholderData && !!history && Math.abs(Date.parse(history.from) / 1000 - range.from) > 180;

    const own = smoke?.top ?? null;
    useEffect(() => onTop(row.key, own), [onTop, row.key, own]);

    const d = row.device;
    const pausedFrom = !row.group && d.paused ? (d.paused_at ? parseUtc(d.paused_at) : range.from * 1000) : null;
    const worst = history?.worst && row.group?.find((m) => m.id === history.worst?.device_id);
    const message = isError && !history ? "Couldn't load this graph" : smoke && smoke.loss === null && smoke.stats === null && !old ? 'No ping history in this range' : null;

    return (
        <div ref={ref} className={`${COLS} ${old ? 'opacity-60' : ''}`}>
            <RowName row={row} href={devicePageHref(d.id, null, deviceQuery(range))} onName={onExpand} nameTitle={`${expanded ? 'Close' : 'Show'} the full graph. Ctrl+click opens the device's page in a new tab.`} expanded={expanded} onFold={onFold} onOnly={onOnly} />
            <div className="max-sm:order-last max-sm:col-span-2">
                <Plot data={smoke} from={range.from * 1000} to={range.to * 1000} top={top} lossColumns={lossColumns} label={`Latency and packet loss for ${rowName(row)}`} message={message} pausedFrom={pausedFrom} />
            </div>
            <Figures data={smoke} title={worst && history?.worst && history.worst.loss_pct > 0 ? `Typical latency, and the loss of the worst one: ${worst.name}` : row.group ? 'Typical latency and worst loss of these devices' : undefined} />
        </div>
    );
}

/** The averages, or what they were at the moment the mouse is over on any graph. */
const Figures = memo(function Figures({ data, title }: { data: SmokeData | null; title?: string }) {
    const t = useHoverTime();
    const s = t !== null && data && data.steps.length > 0 ? data.steps[Math.floor((t - data.steps[0].t) / data.stepMs)] : undefined;
    const median = s ? s.median : (data?.stats?.avg ?? null);
    const loss = s ? s.loss : (data?.loss?.avg ?? null);
    return (
        <span title={title} className="grid grid-cols-[4.25rem_1fr] gap-2 whitespace-nowrap text-right font-mono text-[11px] tabular-nums text-white/75">
            <span>{median === null ? (loss !== null ? 'no reply' : '-') : fmtValue(median, 'ms')}</span>
            <span className={loss !== null && loss >= 1 ? 'text-rose-300' : ''}>{loss === null ? '-' : fmtValue(loss, '%')}</span>
        </span>
    );
});

const Plot = memo(function Plot({ data, from, to, top, lossColumns, label, message, pausedFrom }: { data: SmokeData | null; from: number; to: number; top: number | null; lossColumns: boolean; label: string; message: string | null; pausedFrom: number | null }) {
    const wrapRef = useRef<HTMLDivElement>(null);
    const [W, setW] = useState(0);
    const hatch = `strip-${useId().replace(/:/g, '')}`;
    useEffect(() => {
        const el = wrapRef.current;
        if (!el) return;
        const ro = new ResizeObserver((e) => setW(Math.round(e[0].contentRect.width)));
        ro.observe(el);
        return () => ro.disconnect();
    }, []);
    const span = Math.max(1, to - from);
    const yMax = top ?? data?.top ?? 1;
    const paths = useMemo(() => (data && W > 0 ? smokePaths(data, from, span, { l: 0, t: 1, w: W, h: H - 1 }, yMax, MARKS) : null), [data, from, span, W, yMax]);
    const pausedAt = pausedFrom !== null && pausedFrom < to ? ((Math.max(pausedFrom, from) - from) / span) * W : null;

    return (
        <div
            ref={wrapRef}
            className="relative overflow-hidden rounded-md bg-white/[0.025]"
            style={{ height: H }}
            onPointerMove={(e) => {
                const box = e.currentTarget.getBoundingClientRect();
                setHoverTime(from + Math.min(1, Math.max(0, (e.clientX - box.left) / box.width)) * span);
            }}
            onPointerLeave={() => setHoverTime(null)}
        >
            {W > 0 && (
                <svg viewBox={`0 0 ${W} ${H}`} width={W} height={H} className="block" role="img" aria-label={label}>
                    {paths && (
                        <>
                            <path d={paths.down} style={{ fill: LOSS_BANDS[LOSS_BANDS.length - 1].color }} fillOpacity={0.25} />
                            {lossColumns && paths.columns.map((d, i) => (d ? <path key={i} d={d} style={{ fill: LOSS_BANDS[i].color }} fillOpacity={0.2} /> : null))}
                            <path d={paths.outer} style={{ fill: axis(0.12) }} />
                            <path d={paths.half} style={{ fill: axis(0.24) }} />
                            {paths.medians.map((d, i) => (d ? <path key={i} d={d} fill="none" style={{ stroke: LOSS_BANDS[i].color }} strokeWidth={1.8} /> : null))}
                            {paths.blocks.map((d, i) => (d ? <path key={i} d={d} style={{ fill: LOSS_BANDS[i].color }} /> : null))}
                        </>
                    )}
                    {pausedAt !== null && (
                        <>
                            <defs>
                                <pattern id={hatch} width={8} height={8} patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
                                    <rect width={4} height={8} style={{ fill: axis(0.08) }} />
                                </pattern>
                            </defs>
                            <rect x={pausedAt} y={0} width={W - pausedAt} height={H} fill={`url(#${hatch})`} />
                        </>
                    )}
                </svg>
            )}
            <Crosshair from={from} span={span} />
            {message && <span className="pointer-events-none absolute inset-0 grid place-items-center text-[11px] text-white/45">{message}</span>}
        </div>
    );
});

/** On its own, so moving the mouse doesn't redraw the strip. */
function Crosshair({ from, span }: { from: number; span: number }) {
    const t = useHoverTime();
    if (t === null || t < from || t > from + span) return null;
    return <span aria-hidden className="pointer-events-none absolute inset-y-0 w-px" style={{ left: `${((t - from) / span) * 100}%`, backgroundColor: axis(0.4) }} />;
}
