import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { ArrowSquareOut } from '@phosphor-icons/react';
import { fetchHistory, type HistoryResult, type HistorySeries } from '../../device-page/api/devicePage';
import { TimeChart, type ChartLine, type ChartRefLine, type ChartSpan } from '../../device-page/components/TimeChart';
import { fmtStamp, fmtValue } from '../../device-page/lib/format';
import { openDevicePage } from '../../device-page/lib/location';
import { GRAPH_PALETTE } from '../../graphs/components/GraphChart';
import { parseUtc } from '../../../lib/parseUtc';
import type { AlertEvent } from '../../../types';

/**
 * The small graphs under a connection or site health alert: latency and loss on the device, and the
 * traffic on its WAN port or uplink, from a few hours before the breach to an hour after it cleared, with
 * the breach shaded and the usual figures and limits the alert was judged against drawn as lines.
 * Everything comes from the device history endpoint and the alert's own evidence.
 */

const BEFORE_MS = 3 * 3600_000;
const AFTER_MS = 3600_000;
const LONGEST_MS = 7 * 86_400_000; // a long alert shows its last week
const POINTS = 240;

const USUAL = 'rgb(var(--graph-axis) / 0.55)';
const LIMIT = '#f59e0b';
const BREACH = 'rgba(244, 63, 94, 0.09)';
const LATENCY = GRAPH_PALETTE[0];
const LOSS = '#f43f5e';
const IN = GRAPH_PALETTE[2];
const OUT = GRAPH_PALETTE[0];

const num = (v: unknown): number | null => (typeof v === 'number' && Number.isFinite(v) ? v : null);
const obj = (v: unknown): Record<string, unknown> | null => (v !== null && typeof v === 'object' && !Array.isArray(v) ? (v as Record<string, unknown>) : null);

/** The parts of a connection health alert's evidence the graphs use. Old alerts may lack any of them. */
interface Evidence {
    speedAlert: boolean;
    latency: { p10: number | null; usualP50: number | null; usualP90: number | null; limit: number | null } | null;
    loss: { pct: number | null; usual: number | null; limit: number | null } | null;
    drops: number | null;
    port: { deviceId: number; interfaceId: number; name: string; speedMbps: number | null; usualSpeedMbps: number | null } | null;
    changedAt: number | null;
}

function readEvidence(e: AlertEvent): Evidence {
    const ev = e.evidence ?? {};
    const speedAlert = e.cause === 'port_speed' || num(ev.usual_speed_mbps) !== null;
    const lat = obj(ev.latency);
    const loss = obj(ev.loss);
    const traffic = obj(ev.traffic);

    let port: Evidence['port'] = null;
    if (speedAlert && e.device_id !== null && num(ev.interface_id) !== null) {
        port = {
            // An uplink's port can be on the upstream's end of the link.
            deviceId: num(ev.port_device_id) ?? e.device_id,
            interfaceId: num(ev.interface_id) as number,
            name: String(ev.port ?? 'WAN port'),
            speedMbps: num(ev.speed_mbps),
            usualSpeedMbps: num(ev.usual_speed_mbps),
        };
    } else if (traffic && num(traffic.interface_id) !== null && num(traffic.device_id) !== null) {
        port = {
            deviceId: num(traffic.device_id) as number,
            interfaceId: num(traffic.interface_id) as number,
            name: String(traffic.port ?? 'WAN port'),
            speedMbps: num(traffic.speed_mbps),
            usualSpeedMbps: null,
        };
    }

    return {
        speedAlert,
        latency: lat ? { p10: num(lat.p10_ms), usualP50: num(lat.usual_p50_ms), usualP90: num(lat.usual_p90_ms), limit: num(lat.limit_ms) } : null,
        loss: loss ? { pct: num(loss.pct), usual: num(loss.usual_pct), limit: num(loss.limit_pct) } : null,
        drops: num(ev.drops),
        port,
        changedAt: typeof ev.changed_at === 'string' ? parseUtc(ev.changed_at) : null,
    };
}

/** Whether an alert has graphs to show. A restart has nothing to draw. */
export function hasAlertGraphs(e: AlertEvent): boolean {
    return (e.condition === 'connection_health' || e.condition === 'site_health') && e.device_id !== null && e.cause !== 'restarting';
}

/** The current minute, ticking while `live`. */
function useNow(live: boolean): number {
    const floor = () => Math.floor(Date.now() / 60_000) * 60_000;
    const [now, setNow] = useState(floor);
    useEffect(() => {
        if (!live) return;
        const t = window.setInterval(() => setNow(floor()), 60_000);
        return () => window.clearInterval(t);
    }, [live]);
    return now;
}

function bucketTimes(r: HistoryResult): number[] {
    const t0 = parseUtc(r.origin);
    return Array.from({ length: r.count }, (_, i) => t0 + i * r.step * 1000);
}

function useAlertHistory(deviceId: number | null, family: string, metrics: string[], keys: string[] | undefined, from: number, to: number, live: boolean) {
    const q = { family, metrics, keys, from: Math.floor(from / 1000), to: Math.floor(to / 1000), points: POINTS };
    return useQuery({
        queryKey: ['alert-graphs', deviceId, q],
        queryFn: () => fetchHistory(deviceId as number, q),
        enabled: deviceId !== null,
        placeholderData: keepPreviousData,
        staleTime: 30_000,
        refetchInterval: live ? 60_000 : false,
        retry: false,
    });
}

function line(s: HistorySeries | undefined, id: string, label: string, color: string, extra: Partial<ChartLine> = {}): ChartLine[] {
    return s ? [{ id, label, color, values: s.avg, stats: s.stats, ...extra }] : [];
}

function Graph({ title, note, children }: { title: string; note?: string | null; children: ReactNode }) {
    return (
        <div>
            <div className="mb-0.5 flex items-baseline gap-2 text-[11px]">
                <span className="font-medium text-white/60">{title}</span>
                {note && <span className="truncate text-white/35">{note}</span>}
            </div>
            {children}
        </div>
    );
}

function Failed({ error }: { error: unknown }) {
    const status = (error as { response?: { status?: number } })?.response?.status;
    return (
        <p className="py-3 text-[11px] text-white/40">
            {status === 403 || status === 404 ? 'This device isn\'t one you can see.' : 'Couldn\'t load the graph.'}
        </p>
    );
}

export function AlertGraphs({ event }: { event: AlertEvent }) {
    const ev = useMemo(() => readEvidence(event), [event]);
    const live = event.status === 'firing';
    const now = useNow(live);

    // The breach: from when it started (when a speed alert's port changed) to when it cleared.
    const start = ev.speedAlert && ev.changedAt !== null ? ev.changedAt : parseUtc(event.breach_started_at ?? event.fired_at);
    const end = event.resolved_at ? parseUtc(event.resolved_at) : now;
    const to = Math.min(now, end + AFTER_MS);
    const from = Math.max(start - BEFORE_MS, to - LONGEST_MS);
    const domain: [number, number] = [from, to];
    const spans: ChartSpan[] = [{ id: 'breach', from: start, to: end, color: BREACH }];

    const ping = useAlertHistory(ev.speedAlert ? null : event.device_id, 'ping', ['rtt_ms', 'loss_pct'], undefined, from, to, live);
    const traffic = useAlertHistory(ev.port?.deviceId ?? null, 'interface', ['bps_in', 'bps_out'], ev.port ? [String(ev.port.interfaceId)] : undefined, from, to, live);

    const latencyRefs = useMemo<ChartRefLine[]>(() => {
        const out: ChartRefLine[] = [];
        if (ev.latency?.usualP50 != null) out.push({ id: 'usual', label: 'Usual', value: ev.latency.usualP50, color: USUAL });
        if (ev.latency?.limit != null) out.push({ id: 'limit', label: 'Limit', value: ev.latency.limit, color: LIMIT });
        return out;
    }, [ev]);
    const lossRefs = useMemo<ChartRefLine[]>(() => {
        const out: ChartRefLine[] = [];
        if (ev.loss?.usual != null && ev.loss.usual >= 0.1) out.push({ id: 'usual', label: 'Usual', value: ev.loss.usual, color: USUAL });
        if (ev.loss?.limit != null) out.push({ id: 'limit', label: 'Limit', value: ev.loss.limit, color: LIMIT });
        return out;
    }, [ev]);
    const trafficRefs = useMemo<ChartRefLine[]>(() => {
        const out: ChartRefLine[] = [];
        if (ev.port?.speedMbps) out.push({ id: 'speed', label: ev.speedAlert ? 'Now' : 'Port speed', value: ev.port.speedMbps * 1e6, color: LIMIT });
        if (ev.port?.usualSpeedMbps) out.push({ id: 'was', label: 'Was', value: ev.port.usualSpeedMbps * 1e6, color: USUAL });
        return out;
    }, [ev]);

    const pingTimes = useMemo(() => (ping.data ? bucketTimes(ping.data) : []), [ping.data]);
    const rtt = ping.data?.series.find((s) => s.metric === 'rtt_ms');
    const loss = ping.data?.series.find((s) => s.metric === 'loss_pct');
    const latencyLines = useMemo(() => line(rtt, 'rtt', 'Round trip', LATENCY, { hi: rtt?.max, lo: rtt?.min }), [rtt]);
    const lossLines = useMemo(() => line(loss, 'loss', 'Packet loss', LOSS, { area: true }), [loss]);

    const trafficTimes = useMemo(() => (traffic.data ? bucketTimes(traffic.data) : []), [traffic.data]);
    const trafficLines = useMemo(() => {
        const s = traffic.data?.series ?? [];
        return [
            ...line(s.find((x) => x.metric === 'bps_in'), 'in', 'In', IN, { area: true }),
            ...line(s.find((x) => x.metric === 'bps_out'), 'out', 'Out', OUT, { mirrored: true, area: true }),
        ];
    }, [traffic.data]);

    const stepMs = (r: HistoryResult | undefined) => (r ? r.step * 1000 : 60_000);
    const portOnOther = ev.port !== null && ev.port.deviceId !== event.device_id;
    const site = event.condition === 'site_health';
    const segment = event.cause === 'segment'; // latency against the rest of the site: no port to show

    return (
        <div className="mt-1.5 space-y-2 rounded-xl bg-white/[0.02] px-3 py-2.5 ring-1 ring-white/[0.06]">
            {!ev.speedAlert && (
                <>
                    <Graph
                        title="Latency"
                        note={ev.latency?.p10 != null ? `fastest ${fmtValue(ev.latency.p10, 'ms')} when it fired, usually up to ${fmtValue(ev.latency.usualP90, 'ms')}` : null}
                    >
                        {ping.isError ? (
                            <Failed error={ping.error} />
                        ) : (
                            <TimeChart times={pingTimes} stepMs={stepMs(ping.data)} lines={latencyLines} unit="ms" domain={domain} refs={latencyRefs} spans={spans} height={120} loading={ping.isLoading} />
                        )}
                    </Graph>
                    <Graph
                        title="Packet loss"
                        note={[
                            ev.loss?.pct != null ? `${fmtValue(ev.loss.pct, '%')} over the hour when it fired` : null,
                            ev.drops ? `${ev.drops} drop${ev.drops === 1 ? '' : 's'} in 30 min` : null,
                        ].filter(Boolean).join(' · ') || null}
                    >
                        {!ping.isError && (
                            <TimeChart times={pingTimes} stepMs={stepMs(ping.data)} lines={lossLines} unit="%" domain={domain} refs={lossRefs} spans={spans} height={80} loading={ping.isLoading} />
                        )}
                    </Graph>
                </>
            )}
            {segment ? null : ev.port ? (
                <Graph
                    title={`${site ? 'Uplink' : 'WAN'} traffic, ${ev.port.name}`}
                    note={portOnOther ? (site ? 'on the upstream end of the link' : 'on the router at the other end of the link') : null}
                >
                    {traffic.isError ? (
                        <Failed error={traffic.error} />
                    ) : (
                        <TimeChart times={trafficTimes} stepMs={stepMs(traffic.data)} lines={trafficLines} unit="bps" domain={domain} refs={trafficRefs} spans={spans} height={100} loading={traffic.isLoading} />
                    )}
                </Graph>
            ) : (
                <p className="text-[11px] text-white/35">No WAN port traffic recorded with this alert.</p>
            )}
            <div className="flex items-center gap-3 text-[10px] text-white/35">
                <span className="flex items-center gap-1">
                    <span className="inline-block h-2 w-3 rounded-sm" style={{ backgroundColor: 'rgba(244, 63, 94, 0.35)' }} /> breach
                </span>
                <span className="flex items-center gap-1">
                    <span className="inline-block h-0 w-3 border-t border-dashed" style={{ borderColor: LIMIT }} /> limit
                </span>
                <span className="flex items-center gap-1">
                    <span className="inline-block h-0 w-3 border-t border-dashed" style={{ borderColor: USUAL }} /> usual
                </span>
                <span className="min-w-0 flex-1 truncate text-right">
                    {fmtStamp(from)} to {fmtStamp(to)}
                </span>
                {event.device_id !== null && (
                    <button
                        onClick={() =>
                            openDevicePage(
                                event.device_id as number,
                                null,
                                new URLSearchParams({ tab: 'graphs', from: String(Math.floor(from / 1000)), to: String(Math.floor(to / 1000)) }),
                            )
                        }
                        className="flex shrink-0 items-center gap-1 text-white/50 hover:text-white/85"
                    >
                        Device graphs <ArrowSquareOut weight="bold" className="h-3 w-3" />
                    </button>
                )}
            </div>
        </div>
    );
}
