import { memo, useEffect, useId, useMemo, useRef, useState, type PointerEvent as ReactPointerEvent } from 'react';
import { fmtStamp, fmtTick, fmtValue } from '../../device-page/lib/format';
import { setHoverTime, useHoverTime } from '../../device-page/lib/hoverSync';
import { svgPoint } from '../../../lib/svgPoint';
import { LOSS_BANDS, lossBand, type SmokeData, type SmokeStep } from '../lib/smoke';

/**
 * A Smokeping-style graph: the median latency as a line coloured by packet loss, over grey smoke
 * that's darkest where most readings fell, with a red column where nothing answered. A step with
 * any loss also gets a faint column and a block on the 0 line in its loss colour, easy to spot.
 * Everything is a handful of combined paths, not a shape per step. It shares the device page's
 * crosshair, so hovering one graph reads the same moment on all of them.
 */

const PAD = { t: 8, r: 8, b: 22, l: 56 };
const axis = (a: number) => `rgb(var(--graph-axis) / ${a})`;
const DOWN = '#f43f5e';
/** The loss markers: the narrowest a column and a block are drawn, and the block's height, in px. */
const COLUMN_MIN = 5;
const BLOCK_MIN = 3;
const BLOCK_H = 6;

interface Props {
    data: SmokeData | null;
    from: number; // epoch ms
    to: number;
    height: number;
    top?: number | null; // the y axis maximum, when graphs share one
    lossColumns?: boolean; // the faint column behind each step with loss (the block on the 0 line stays)
    label: string;
    message?: string | null; // drawn over an empty plot
    /** A paused device: from here (ms) to the end the plot is hatched, as nothing was pinged. */
    pausedFrom?: number | null;
    pausedLabel?: string;
    onZoom: (fromMs: number, toMs: number) => void;
}

/** The outline of a band between two values of each step, split where nothing answered. */
function band(steps: SmokeStep[], x: (t: number) => string, y: (v: number) => string, stepMs: number, lo: keyof SmokeStep, hi: keyof SmokeStep): string {
    let d = '';
    for (let i = 0; i < steps.length; i++) {
        if (steps[i].median === null) continue;
        let j = i;
        while (j + 1 < steps.length && steps[j + 1].median !== null) j++;
        d += `M${x(steps[i].t)} ${y(steps[i][hi] as number)}`;
        for (let k = i; k <= j; k++) d += `V${y(steps[k][hi] as number)}H${x(steps[k].t + stepMs)}`;
        for (let k = j; k >= i; k--) d += `V${y(steps[k][lo] as number)}H${x(steps[k].t)}`;
        d += 'Z';
        i = j;
    }
    return d;
}

export function SmokeChart({ data, from, to, height: H, top, lossColumns = true, label, message, pausedFrom = null, pausedLabel, onZoom }: Props) {
    const wrapRef = useRef<HTMLDivElement>(null);
    const [width, setWidth] = useState(0);
    const [drag, setDrag] = useState<{ x0: number; x1: number } | null>(null);
    const clipId = `smoke-${useId().replace(/:/g, '')}`;
    const hatchId = `${clipId}-paused`;

    useEffect(() => {
        const el = wrapRef.current;
        if (!el) return;
        const ro = new ResizeObserver((entries) => setWidth(Math.round(entries[0].contentRect.width)));
        ro.observe(el);
        return () => ro.disconnect();
    }, []);

    const W = Math.max(width, 160);
    const plotW = W - PAD.l - PAD.r;
    const plotH = H - PAD.t - PAD.b;
    const span = Math.max(1, to - from);
    const yMax = top ?? data?.top ?? 1;
    const tAt = (px: number) => from + ((px - PAD.l) / plotW) * span;

    const paths = useMemo(() => {
        if (!data) return null;
        const { steps, stepMs } = data;
        const x = (t: number) => (PAD.l + ((t - from) / span) * plotW).toFixed(1);
        const y = (v: number) => (PAD.t + (1 - Math.min(v, yMax) / yMax) * plotH).toFixed(1);
        const medians = LOSS_BANDS.map(() => '');
        // A step with loss also gets a faint column and a block on the 0 line in its loss colour,
        // a few pixels wide at least: a step can be a pixel wide, and its dash of line is easy to miss.
        const columns = LOSS_BANDS.map(() => '');
        const blocks = LOSS_BANDS.map(() => '');
        const stepW = (stepMs / span) * plotW;
        const base = PAD.t + plotH;
        let down = '';
        for (const s of steps) {
            const band = lossBand(s.loss ?? 0);
            if (s.median !== null) medians[band] += `M${x(s.t)} ${y(s.median)}H${x(s.t + stepMs)}`;
            else if (s.loss !== null) down += `M${x(s.t)} ${PAD.t}H${x(s.t + stepMs)}V${base}H${x(s.t)}Z`;
            if (!s.loss) continue;
            const mid = PAD.l + ((s.t + stepMs / 2 - from) / span) * plotW;
            const col = Math.max(stepW, COLUMN_MIN);
            const blk = Math.max(stepW, BLOCK_MIN);
            if (s.median !== null) columns[band] += `M${(mid - col / 2).toFixed(1)} ${PAD.t}h${col.toFixed(1)}V${base}h${(-col).toFixed(1)}Z`;
            blocks[band] += `M${(mid - blk / 2).toFixed(1)} ${base - BLOCK_H}h${blk.toFixed(1)}v${BLOCK_H}h${(-blk).toFixed(1)}Z`;
        }
        return {
            outer: band(steps, x, y, stepMs, 'low', 'high'),
            whole: band(steps, x, y, stepMs, 'min', 'max'),
            half: band(steps, x, y, stepMs, 'q1', 'q3'),
            medians,
            columns,
            blocks,
            down,
        };
    }, [data, from, span, plotW, plotH, yMax]);

    const ticks = useMemo(() => {
        const n = Math.max(2, Math.min(8, Math.floor(plotW / 110)));
        return Array.from({ length: n + 1 }, (_, i) => from + (span * i) / n);
    }, [plotW, from, span]);

    function pointerX(e: ReactPointerEvent) {
        const p = svgPoint(e.currentTarget as Element, e.clientX, e.clientY);
        return Math.min(PAD.l + plotW, Math.max(PAD.l, p?.x ?? PAD.l));
    }

    return (
        <div ref={wrapRef} className="relative w-full select-none" style={{ height: H }}>
            {width > 0 && (
                <svg viewBox={`0 0 ${W} ${H}`} width={W} height={H} className="block" role="img" aria-label={label}>
                    {[0, 0.25, 0.5, 0.75, 1].map((f) => {
                        const y = PAD.t + (1 - f) * plotH;
                        return (
                            <g key={f}>
                                <line x1={PAD.l} x2={PAD.l + plotW} y1={y} y2={y} style={{ stroke: axis(f === 0 ? 0.2 : 0.07) }} />
                                {f % 0.5 === 0 && (data?.top || top) && (
                                    <text x={PAD.l - 6} y={y + 3} textAnchor="end" fontSize={10} style={{ fill: axis(0.5) }}>
                                        {f === 0 ? '0' : fmtValue(yMax * f, 'ms')}
                                    </text>
                                )}
                            </g>
                        );
                    })}
                    {ticks.map((t, i) => (
                        <text
                            key={i}
                            x={PAD.l + ((t - from) / span) * plotW}
                            y={H - 6}
                            fontSize={10}
                            textAnchor={i === 0 ? 'start' : i === ticks.length - 1 ? 'end' : 'middle'}
                            style={{ fill: axis(0.45) }}
                        >
                            {fmtTick(t, span / 1000)}
                        </text>
                    ))}
                    <defs>
                        <clipPath id={clipId}>
                            <rect x={PAD.l} y={PAD.t - 2} width={plotW} height={plotH + 4} />
                        </clipPath>
                    </defs>
                    {paths && (
                        <g clipPath={`url(#${clipId})`}>
                            <path d={paths.down} style={{ fill: DOWN }} fillOpacity={0.2} />
                            {lossColumns && paths.columns.map((d, i) => (d ? <path key={i} d={d} style={{ fill: LOSS_BANDS[i].color }} fillOpacity={0.2} /> : null))}
                            <path d={paths.outer} style={{ fill: axis(0.12) }} />
                            <path d={paths.whole} style={{ fill: axis(0.18) }} />
                            <path d={paths.half} style={{ fill: axis(0.24) }} />
                            {paths.medians.map((d, i) => (d ? <path key={i} d={d} fill="none" style={{ stroke: LOSS_BANDS[i].color }} strokeWidth={2.4} /> : null))}
                            {paths.blocks.map((d, i) => (d ? <path key={i} d={d} style={{ fill: LOSS_BANDS[i].color }} /> : null))}
                        </g>
                    )}
                    {pausedFrom !== null && pausedFrom < to && (() => {
                        // Paused: nothing was pinged from here on, so the gap is marked rather than left blank.
                        const x0 = PAD.l + ((Math.max(pausedFrom, from) - from) / span) * plotW;
                        const w = PAD.l + plotW - x0;
                        return (
                            <g>
                                <defs>
                                    <pattern id={hatchId} width={8} height={8} patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
                                        <rect width={4} height={8} style={{ fill: axis(0.08) }} />
                                    </pattern>
                                </defs>
                                <rect x={x0} y={PAD.t} width={w} height={plotH} fill={`url(#${hatchId})`} />
                                {pausedFrom > from && <line x1={x0} x2={x0} y1={PAD.t} y2={PAD.t + plotH} strokeDasharray="3 3" style={{ stroke: axis(0.35) }} />}
                                {pausedLabel && w > 150 && (
                                    <text x={x0 + w / 2} y={PAD.t + plotH / 2 + 4} textAnchor="middle" fontSize={11} style={{ fill: axis(0.65) }}>
                                        {pausedLabel}
                                    </text>
                                )}
                            </g>
                        );
                    })()}
                    {drag && <rect x={Math.min(drag.x0, drag.x1)} y={PAD.t} width={Math.abs(drag.x1 - drag.x0)} height={plotH} style={{ fill: axis(0.12), stroke: axis(0.3) }} />}
                    <rect
                        x={PAD.l}
                        y={PAD.t}
                        width={plotW}
                        height={plotH}
                        fill="transparent"
                        style={{ cursor: 'crosshair', touchAction: 'pan-y' }}
                        onPointerMove={(e) => {
                            const px = pointerX(e);
                            setHoverTime(tAt(px));
                            if (drag) setDrag({ ...drag, x1: px });
                        }}
                        onPointerLeave={() => setHoverTime(null)}
                        onPointerDown={(e) => {
                            if (e.button !== 0) return;
                            (e.currentTarget as Element).setPointerCapture(e.pointerId);
                            const px = pointerX(e);
                            setDrag({ x0: px, x1: px });
                        }}
                        onPointerUp={() => {
                            if (drag && Math.abs(drag.x1 - drag.x0) > 4) onZoom(tAt(Math.min(drag.x0, drag.x1)), tAt(Math.max(drag.x0, drag.x1)));
                            setDrag(null);
                        }}
                        onPointerCancel={() => setDrag(null)}
                    />
                </svg>
            )}
            {width > 0 && data && <Readout data={data} from={from} span={span} W={W} H={H} plotW={plotW} plotH={plotH} />}
            {message && <div className="pointer-events-none absolute inset-0 grid place-items-center text-xs text-white/50">{message}</div>}
        </div>
    );
}

/** The shared crosshair and what it's over. On its own, so moving the mouse doesn't redraw the graph. */
const Readout = memo(function Readout({ data, from, span, W, H, plotW, plotH }: { data: SmokeData; from: number; span: number; W: number; H: number; plotW: number; plotH: number }) {
    const t = useHoverTime();
    if (t === null || t < from || t > from + span || data.steps.length === 0) return null;
    const s = data.steps[Math.floor((t - data.steps[0].t) / data.stepMs)];
    if (!s) return null;
    const px = PAD.l + ((t - from) / span) * plotW;
    return (
        <>
            <svg aria-hidden className="pointer-events-none absolute inset-0" width={W} height={H} viewBox={`0 0 ${W} ${H}`}>
                <line x1={px} x2={px} y1={PAD.t} y2={PAD.t + plotH} style={{ stroke: axis(0.35) }} />
            </svg>
            <div
                className="pointer-events-none absolute top-1 z-10 rounded-lg bg-surface/95 px-2.5 py-1.5 text-[11px] text-white/60 shadow-[0_8px_24px_-8px_rgba(0,0,0,0.8)] ring-1 ring-white/10"
                style={px / W > 0.6 ? { right: `${W - px + 10}px` } : { left: `${px + 10}px` }}
            >
                <div className="mb-0.5 whitespace-nowrap font-mono text-[10px] text-white/45">{fmtStamp(s.t)}</div>
                {s.readings === 0 ? (
                    <div>Nothing recorded</div>
                ) : (
                    <div className="grid grid-cols-[auto_auto] gap-x-3 whitespace-nowrap">
                        <span>Median</span>
                        <span className="text-right font-mono tabular-nums text-white/85">{s.median === null ? 'no reply' : fmtValue(s.median, 'ms')}</span>
                        {s.median !== null && (
                            <>
                                <span>Range</span>
                                <span className="text-right font-mono tabular-nums text-white/85">
                                    {fmtValue(s.low, 'ms')} - {fmtValue(s.high, 'ms')}
                                </span>
                            </>
                        )}
                        <span>Loss</span>
                        <span className="text-right font-mono tabular-nums text-white/85">{fmtValue(s.loss, '%')}</span>
                    </div>
                )}
            </div>
        </>
    );
});
