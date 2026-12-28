import { useEffect, useMemo } from 'react';
import { useInView } from '../../device-page/components/HistoryGraph';
import { openDevicePage } from '../../device-page/lib/location';
import { fmtValue } from '../../device-page/lib/format';
import type { GraphRange } from '../../device-page/lib/range';
import { SCOPE_DEVICE_TYPES } from '../../../lib/scope';
import { StatusDot } from '../../../components/StatusDot';
import { parseUtc } from '../../../lib/parseUtc';
import { pausedSince } from '../../../lib/paused';
import { SMOKE_METRICS, buildSmoke, smokePoints } from '../lib/smoke';
import { useSmokeHistory } from '../api/smokeshow';
import { rowName, type SmokeRow } from '../lib/rows';
import { SmokeChart } from './SmokeChart';
import { RowName } from './SmokeStrip';

const DOT: Record<string, string> = { up: 'bg-emerald-400', down: 'bg-rose-500' };

/**
 * One device's smoke graph with its figures, or several alike ones' as one. Only fetches while it's
 * on (or near) the screen.
 */
export function SmokeCard({
    row,
    place = false,
    range,
    compact,
    top,
    lossColumns,
    onTop,
    onZoom,
    onFold,
    onOnly = null,
}: {
    row: SmokeRow;
    /** Show where it sits in the topology, indented under its parent. The graph itself never is, so times line up. */
    place?: boolean;
    range: GraphRange;
    compact: boolean;
    top: number | null; // the shared y axis maximum, or null for its own
    lossColumns: boolean;
    onTop: (key: string, top: number | null) => void;
    onZoom: (fromMs: number, toMs: number) => void;
    onFold?: () => void;
    onOnly?: (() => void) | null;
}) {
    const { device, group } = row;
    const name = rowName(row);
    const [ref, inView] = useInView<HTMLElement>();
    const span = range.to - range.from;
    const { data: history, isError, isPlaceholderData } = useSmokeHistory((group ?? [device]).map((d) => d.id), { family: 'ping', metrics: SMOKE_METRICS, from: range.from, to: range.to, points: smokePoints(span) }, inView, range.live);
    // While a new range loads the previous one's data is still here: built for its own length.
    const smoke = useMemo(() => (history ? buildSmoke(history, (Date.parse(history.to) - Date.parse(history.from)) / 1000) : null), [history]);

    // Still the last range's data, so dim it. A live range moving on a minute doesn't count.
    const old = isPlaceholderData && !!history && (Math.abs(Date.parse(history.to) / 1000 - range.to) > 180 || Math.abs(Date.parse(history.from) / 1000 - range.from) > 180);

    const own = smoke?.top ?? null;
    useEffect(() => onTop(row.key, own), [onTop, row.key, own]);

    const type = SCOPE_DEVICE_TYPES.find((t) => t.value === device.device_type)?.label;
    const open = () => openDevicePage(device.id, null, deviceQuery(range));
    const worst = history?.worst && history.worst.loss_pct > 0 ? group?.find((d) => d.id === history.worst?.device_id) : undefined;
    const height = compact ? 140 : 170;
    // Paused: no pings since, so its status is frozen. Say when, and hatch that part of the graph.
    const paused = device.paused === true && !group;
    const since = paused ? pausedSince(device.paused_at) : null;
    const pausedFrom = paused ? (device.paused_at ? parseUtc(device.paused_at) : null) : null;
    const message = isError && !history ? "Couldn't load this graph." : !smoke ? 'Loading...' : smoke.loss === null && smoke.stats === null && !old ? 'No ping history in this range.' : null;

    return (
        <section ref={ref} className={`min-w-0 rounded-2xl bg-white/[0.02] p-3 ring-1 ring-white/[0.06] transition-opacity ${old ? 'opacity-60' : ''}`}>
            <div className={`mb-1.5 flex flex-wrap items-baseline gap-x-4 gap-y-0.5 px-1 ${compact ? '' : 'justify-between'}`}>
                {place ? (
                    <h3 className="min-w-0 max-w-full">
                        <RowName row={row} onName={open} nameTitle="Open this device's graphs" onFold={onFold ?? (() => undefined)} onOnly={onOnly} />
                    </h3>
                ) : (
                    <h3 className="flex min-w-0 max-w-full items-center gap-2 text-[13px] font-semibold text-white/90">
                        {paused ? (
                            <StatusDot status={device.status} paused pausedAt={device.paused_at} />
                        ) : (
                            <span aria-hidden className={`h-[7px] w-[7px] shrink-0 rounded-full ${DOT[device.status] ?? 'bg-white/30'}`} />
                        )}
                        <button type="button" onClick={open} title="Open this device's graphs" className="min-w-0 truncate hover:text-emerald-300 max-sm:min-h-9">
                            {device.name}
                        </button>
                        <span className="shrink-0 text-xs font-normal text-white/45">
                            {type}
                            {paused ? `, paused${since ? ` since ${since}` : ''}` : device.status === 'down' ? ', down now' : ''}
                        </span>
                    </h3>
                )}
                <div className={`flex flex-wrap gap-x-3.5 gap-y-0.5 font-mono text-[11px] tabular-nums text-white/75 ${compact ? 'basis-full' : ''}`}>
                    {smoke && smoke.stats && (
                        <>
                            <Figure label={group ? 'typical' : 'median'} title={group ? 'The median of these devices, averaged over the range' : 'Average of the median line over the range'} value={`${fmtValue(smoke.stats.avg, 'ms')} avg`} />
                            {!compact && <Figure label="max" value={fmtValue(smoke.stats.max, 'ms')} />}
                            {!compact && <Figure label="min" value={fmtValue(smoke.stats.min, 'ms')} />}
                            {range.live && <Figure label="now" value={paused ? 'paused' : smoke.now === null ? 'no reply' : fmtValue(smoke.now, 'ms')} />}
                        </>
                    )}
                    {smoke && !smoke.stats && smoke.loss && <span className="text-rose-300">No replies in this range</span>}
                    {smoke?.loss && <Figure label={group ? 'worst loss' : 'loss'} title={worst ? `The most any of them lost: ${worst.name}` : undefined} value={`${fmtValue(smoke.loss.avg, '%')}${compact ? '' : ` avg, ${fmtValue(smoke.loss.max, '%')} max`}`} />}
                    {/* keeps the row's height while it loads */}
                    {!smoke && <span aria-hidden>&nbsp;</span>}
                </div>
            </div>
            <SmokeChart data={smoke} from={range.from * 1000} to={range.to * 1000} height={height} top={top} lossColumns={lossColumns} label={`Latency and packet loss for ${name}`} message={message} pausedFrom={pausedFrom} pausedLabel={since ? `Paused: not pinged since ${since}` : 'Paused: not pinged'} onZoom={onZoom} />
        </section>
    );
}

function Figure({ label, value, title }: { label: string; value: string; title?: string }) {
    return (
        <span title={title}>
            <span className="text-white/45">{label}</span> {value}
        </span>
    );
}

/** The device page's Graphs tab over the same time. */
function deviceQuery(range: GraphRange): URLSearchParams {
    const q = new URLSearchParams({ tab: 'graphs' });
    if (range.preset) q.set('range', range.preset);
    else {
        q.set('from', String(range.from));
        q.set('to', String(range.to));
    }
    return q;
}
