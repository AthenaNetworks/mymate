import { useMemo, useState } from 'react';
import { CaretDown, CaretRight, MagnifyingGlass } from '@phosphor-icons/react';
import { useDeviceInterfaces } from '../../topology/api/getDeviceInterfaces';
import { linkColor } from '../../topology/lib/linkColor';
import { formatRate } from '../../../lib/formatRate';
import { openDevicePage } from '../lib/location';
import { fmtValue } from '../lib/format';
import { isSpare, trunkHint, trunkLabel, trunksOf } from '../lib/trunks';
import { Empty } from './ui';
import type { Device, NetworkInterface } from '../../../types';

function speedLabel(mbps: number | null): string {
    if (!mbps) return '-';
    return mbps >= 1000 ? `${(mbps / 1000).toFixed(mbps % 1000 === 0 ? 0 : 1)}G` : `${mbps}M`;
}

/**
 * Errors plus discards per second on a port right now, from the rates on the interface row. The
 * live stream patches those rows, so the column moves as the port does. Null when the port has
 * never reported any of them (copper on a box that doesn't expose the counters, a ping-only end).
 */
function portErrors(i: NetworkInterface): number | null {
    const vals = [i.errors_in, i.errors_out, i.discards_in, i.discards_out].filter((v): v is number => v != null);
    return vals.length ? vals.reduce((a, b) => a + b, 0) : null;
}

// A port, or the row that trunks not in use are folded into.
type Row = { i: NetworkInterface; member: boolean; open: boolean } | { fold: number; open: boolean };

/**
 * Every interface with its state and current load. Click through to the port page. A trunk's member
 * ports are listed under it rather than again in the main list; a trunk that lost a member starts open.
 * Trunks that have never been up are folded into one row at the end.
 */
export function PortsTab({ device, params }: { device: Device; params: URLSearchParams }) {
    const { data: ifaces, isLoading } = useDeviceInterfaces(device.id);
    const [query, setQuery] = useState('');

    const [trunksOnly, setTrunksOnly] = useState(false);
    // Trunks opened or closed by hand; the rest follow their state.
    const [toggled, setToggled] = useState<Record<number, boolean>>({});

    const trunks = useMemo(() => trunksOf(ifaces ?? []), [ifaces]);
    const [unusedOpen, setUnusedOpen] = useState(false);
    const { rows, shown } = useMemo(() => {
        const q = query.trim().toLowerCase();
        const hit = (i: NetworkInterface) => !q || i.name.toLowerCase().includes(q) || (i.description ?? '').toLowerCase().includes(q);
        const main: Row[] = [];
        const unused: Row[] = [];
        let unusedTrunks = 0;
        let shown = 0; // ports folded away under a closed row still count as listed
        for (const i of ifaces ?? []) {
            if (i.aggregate_interface_id != null && trunks.has(i.aggregate_interface_id)) continue;
            const trunk = trunks.get(i.id);
            if (trunksOnly && !trunk) continue;
            if (!trunk) {
                if (!hit(i)) continue;
                main.push({ i, member: false, open: false });
                shown++;
                continue;
            }
            // A search that matches the trunk shows it as usual, one that matches a member opens it.
            const self = hit(i);
            const found = q ? trunk.members.filter(hit) : [];
            if (!self && found.length === 0) continue;
            const open = toggled[i.id] ?? (found.length > 0 || trunk.degraded);
            const members = self ? trunk.members : found;
            const into = trunk.inUse ? main : unused;
            if (!trunk.inUse) unusedTrunks++;
            into.push({ i, member: false, open });
            if (open) for (const m of members) into.push({ i: m, member: true, open: false });
            shown += 1 + members.length;
        }
        if (unusedTrunks === 0) return { rows: main, shown };
        // Searching looks inside the fold too.
        const open = q !== '' || unusedOpen;
        return { rows: [...main, { fold: unusedTrunks, open }, ...(open ? unused : [])], shown };
    }, [ifaces, trunks, query, trunksOnly, toggled, unusedOpen]);
    // Expand or collapse every trunk at once, the "not in use" row included.
    const foldable = rows.filter((r) => 'fold' in r || (trunks.get(r.i.id)?.members.length ?? 0) > 0);
    const allOpen = foldable.every((r) => r.open);
    const setAll = (open: boolean) => {
        setToggled(Object.fromEntries([...trunks.keys()].map((id) => [id, open])));
        setUnusedOpen(open);
    };
    const optical = (ifaces ?? []).some((i) => i.optical_rx_dbm !== null || i.optical_tx_dbm !== null);
    const showErrors = (ifaces ?? []).some((i) => portErrors(i) !== null);

    // keep the graph range when stepping into a port
    const keep = () => {
        const q = new URLSearchParams();
        for (const k of ['range', 'from', 'to', 'cmp']) {
            const v = params.get(k);
            if (v) q.set(k, v);
        }
        return q;
    };

    if (device.poll_method === 'none') return <Empty>Ping-only device, no interfaces are polled.</Empty>;
    if (isLoading) return <p className="text-sm text-white/35">Loading...</p>;
    if ((ifaces ?? []).length === 0) return <Empty>{device.discovery_error ?? 'No interfaces discovered yet, they appear after a poll.'}</Empty>;

    const th = 'px-3 py-2 text-left text-[10px] font-medium uppercase tracking-[0.14em] text-white/30';
    const td = 'px-3 py-2';

    return (
        <div className="space-y-3">
            {device.poll_error && (
                <p className="rounded-lg bg-amber-500/10 px-3 py-2 text-xs text-amber-200 ring-1 ring-amber-400/20">
                    Polling is failing, so these figures are stale: {device.poll_error}
                </p>
            )}
            {device.neighbor_error && (
                <p className="rounded-lg bg-white/[0.03] px-3 py-2 text-xs text-white/50 ring-1 ring-white/[0.06]">
                    Some neighbour or MAC tables couldn't be read at the last discovery, so link suggestions for this device may be missing: {device.neighbor_error}
                </p>
            )}
            <div className="flex flex-wrap items-center gap-3">
            <div className="relative w-full max-w-sm">
                <MagnifyingGlass weight="light" className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-white/30" />
                <input
                    value={query}
                    onChange={(e) => {
                        setQuery(e.target.value);
                        // A new search opens the trunks it finds ports in, even ones closed earlier.
                        setToggled((t) => Object.fromEntries(Object.entries(t).filter(([, open]) => open)));
                    }}
                    placeholder="Search ports..."
                    className="w-full rounded-lg bg-white/[0.04] py-1.5 pr-3 pl-8 text-xs text-white ring-1 ring-white/10 outline-none placeholder:text-white/30 focus:ring-emerald-400/40"
                />
            </div>
            {trunks.size > 0 && (
                <div className="flex gap-1 text-xs" role="group" aria-label="Which ports to show">
                    {[false, true].map((only) => (
                        <button
                            key={String(only)}
                            type="button"
                            aria-pressed={trunksOnly === only}
                            onClick={() => setTrunksOnly(only)}
                            className={`rounded-full px-2.5 py-1 transition-colors ${trunksOnly === only ? 'bg-white/10 text-white' : 'text-white/50 ring-1 ring-white/10 hover:text-white/80'}`}
                        >
                            {only ? `Trunks only (${trunks.size})` : 'All ports'}
                        </button>
                    ))}
                </div>
            )}
            {foldable.length > 0 && (
                <button
                    type="button"
                    onClick={() => setAll(!allOpen)}
                    title={allOpen ? 'Hide the member ports of every trunk' : 'Show the member ports of every trunk, those not in use too'}
                    className="rounded-full px-2.5 py-1 text-xs text-white/50 ring-1 ring-white/10 transition-colors hover:text-white/80 sm:ml-auto"
                >
                    {allOpen ? 'Collapse all' : 'Expand all'}
                </button>
            )}
            </div>
            <div className="overflow-x-auto rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
                <table className="w-full min-w-[46rem] text-xs">
                    <thead className="border-b border-white/[0.06]">
                        <tr>
                            <th className={th}>Port</th>
                            <th className={th}>Status</th>
                            <th className={`${th} text-right`}>Speed</th>
                            <th className={`${th} text-right`}>In</th>
                            <th className={`${th} text-right`}>Out</th>
                            <th className={th}>Util</th>
                            {showErrors && <th className={`${th} text-right`} title="Errors and discards per second, live">Errors</th>}
                            {optical && <th className={`${th} text-right`}>Optical Rx / Tx</th>}
                            <th className={th} />
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((r) => {
                            if ('fold' in r) {
                                return (
                                    <tr key="unused" className="border-b border-white/[0.04] last:border-0">
                                        <td colSpan={7 + (showErrors ? 1 : 0) + (optical ? 1 : 0)} className="p-0">
                                            <button
                                                type="button"
                                                aria-expanded={r.open}
                                                onClick={() => setUnusedOpen(!unusedOpen)}
                                                title="Down, and never seen up since My Mate started watching: empty slots the device always lists, or trunks set up ahead of time."
                                                className="flex w-full items-center gap-1.5 px-3 py-2 text-left text-white/50 transition-colors hover:bg-white/[0.03] hover:text-white/80"
                                            >
                                                {r.open ? <CaretDown weight="bold" className="h-3 w-3" /> : <CaretRight weight="bold" className="h-3 w-3" />}
                                                {r.fold} {r.fold === 1 ? 'trunk' : 'trunks'} not in use
                                            </button>
                                        </td>
                                    </tr>
                                );
                            }
                            const { i, member, open } = r;
                            const trunk = trunks.get(i.id);
                            const parent = member && i.aggregate_interface_id != null ? trunks.get(i.aggregate_interface_id) : undefined;
                            const u = i.util_in !== null || i.util_out !== null ? Math.max(i.util_in ?? 0, i.util_out ?? 0) : null;
                            const err = portErrors(i);
                            return (
                                <tr
                                    key={i.id}
                                    onClick={() => openDevicePage(device.id, i.id, keep())}
                                    className={`cursor-pointer border-b border-white/[0.04] text-white/75 transition-colors last:border-0 hover:bg-white/[0.03] ${member ? 'bg-white/[0.015]' : ''}`}
                                >
                                    <td className={`${td} max-w-[18rem]`}>
                                        <div className={`flex items-center gap-1.5 ${member ? 'pl-5' : ''}`}>
                                            {trunk && trunk.members.length > 0 && (
                                                <button
                                                    type="button"
                                                    aria-expanded={open}
                                                    aria-label={`${open ? 'Hide' : 'Show'} the member ports of ${i.name}`}
                                                    onClick={(e) => {
                                                        e.stopPropagation();
                                                        setToggled((t) => ({ ...t, [i.id]: !open }));
                                                    }}
                                                    className="-m-1 shrink-0 rounded p-1 text-white/45 hover:text-white"
                                                >
                                                    {open ? <CaretDown weight="bold" className="h-3 w-3" /> : <CaretRight weight="bold" className="h-3 w-3" />}
                                                </button>
                                            )}
                                            <span className={`truncate ${member ? 'text-white/65' : 'font-medium text-white/85'}`}>{i.name}</span>
                                            {trunk && (
                                                <span
                                                    title={trunkHint(trunk)}
                                                    className={`shrink-0 rounded px-1.5 py-0.5 text-[10px] ring-1 ${trunk.degraded ? 'text-amber-300 ring-amber-400/30' : 'text-white/50 ring-white/10'}`}
                                                >
                                                    {trunkLabel(trunk)}
                                                </span>
                                            )}
                                        </div>
                                        {i.description && <div className={`truncate text-[10px] text-white/40 ${member ? 'pl-5' : ''}`}>{i.description}</div>}
                                    </td>
                                    <td className={td}>
                                        {trunk && !trunk.inUse ? (
                                            <span className="rounded bg-white/[0.04] px-1.5 py-0.5 text-[10px] font-semibold uppercase text-white/45 ring-1 ring-white/10">not in use</span>
                                        ) : parent && isSpare(parent, i) ? (
                                            <span title="This trunk isn't expected to use every port." className="rounded bg-white/[0.04] px-1.5 py-0.5 text-[10px] font-semibold uppercase whitespace-nowrap text-white/45 ring-1 ring-white/10">not connected</span>
                                        ) : i.oper_status === 'down' ? (
                                            <span className="rounded bg-rose-500/15 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-rose-300 ring-1 ring-rose-400/25">down</span>
                                        ) : trunk?.degraded ? (
                                            <span title={trunkHint(trunk)} className="rounded bg-amber-500/10 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-amber-300 ring-1 ring-amber-400/25">degraded</span>
                                        ) : i.oper_status === 'up' ? (
                                            <span className="rounded bg-emerald-500/10 px-1.5 py-0.5 text-[10px] font-semibold uppercase text-emerald-300 ring-1 ring-emerald-400/20">up</span>
                                        ) : (
                                            <span className="text-white/30">-</span>
                                        )}
                                    </td>
                                    <td className={`${td} text-right font-mono`}>
                                        {speedLabel(i.speed_mbps)}
                                        {trunk?.degraded && i.speed_mbps && trunk.fullMbps !== null && trunk.fullMbps > i.speed_mbps && (
                                            <span className="text-white/40"> of {speedLabel(trunk.fullMbps)}</span>
                                        )}
                                    </td>
                                    <td className={`${td} text-right font-mono tabular-nums`}>{formatRate(i.bps_in)}</td>
                                    <td className={`${td} text-right font-mono tabular-nums`}>{formatRate(i.bps_out)}</td>
                                    <td className={td}>
                                        {u === null ? (
                                            <span className="text-white/30">-</span>
                                        ) : (
                                            <div className="flex items-center gap-2">
                                                <div className="h-1 w-20 overflow-hidden rounded-full bg-white/10">
                                                    <div className="h-full rounded-full" style={{ width: `${Math.min(100, Math.max(0, u))}%`, background: linkColor(u, false) }} />
                                                </div>
                                                <span className="font-mono text-[11px] tabular-nums">{u.toFixed(u < 10 ? 1 : 0)}%</span>
                                            </div>
                                        )}
                                    </td>
                                    {showErrors && <td className={`${td} text-right font-mono tabular-nums ${err !== null && err > 0 ? 'text-amber-300' : ''}`}>{err === null ? '-' : fmtValue(err, 'pps')}</td>}
                                    {optical && (
                                        <td className={`${td} text-right font-mono text-[11px] text-sky-200/70`}>
                                            {i.optical_rx_dbm === null && i.optical_tx_dbm === null ? '-' : `${i.optical_rx_dbm?.toFixed(2) ?? '-'} / ${i.optical_tx_dbm?.toFixed(2) ?? '-'}`}
                                        </td>
                                    )}
                                    <td className={`${td} w-6 text-white/25`}>
                                        <CaretRight weight="bold" className="h-3.5 w-3.5" />
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
            <p className="text-[11px] text-white/30">
                {shown} of {ifaces?.length ?? 0} ports. Rates are the latest poll; open a port for its history and 95th percentile billing.
            </p>
        </div>
    );
}
