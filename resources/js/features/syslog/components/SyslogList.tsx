import { useEffect, useMemo, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { MagnifyingGlass, Pause, Play } from '@phosphor-icons/react';
import { echo } from '../../../lib/echo';
import { relativeTime } from '../../../lib/relativeTime';
import { DevicePicker, type PickedDevice } from '../../../components/DevicePicker';
import { useDebounced } from '../../devices/api/getDevices';
import { openDevicePage } from '../../device-page/lib/location';
import { pullNewer, useSyslog, type SyslogFilters, type SyslogRange } from '../api/syslog';
import { FACILITIES, SEVERITIES, facilityName, severityOf } from '../lib/severity';

const RANGES: { value: SyslogRange | ''; label: string }[] = [
    { value: '15m', label: 'Last 15 minutes' },
    { value: '1h', label: 'Last hour' },
    { value: '6h', label: 'Last 6 hours' },
    { value: '24h', label: 'Last 24 hours' },
    { value: '7d', label: 'Last 7 days' },
    { value: '30d', label: 'Last 30 days' },
    { value: '', label: 'All kept' },
];

const selectCls = 'rounded-lg bg-white/[0.04] px-2 py-1.5 text-xs text-white ring-1 ring-white/10 outline-none transition focus:ring-emerald-400/40';
const inputCls = 'w-full rounded-lg bg-white/[0.04] py-1.5 pl-7 pr-2 text-xs text-white ring-1 ring-white/10 outline-none transition placeholder:text-white/30 focus:ring-emerald-400/40';
const pickerCls = 'w-full rounded-lg bg-white/[0.04] px-2 py-1.5 text-xs text-white ring-1 ring-white/10 outline-none transition focus:ring-emerald-400/40';

/** New lines are fetched at most this often while messages keep arriving. */
const LIVE_PULL_MS = 2000;

function fmtTime(iso: string): string {
    const d = new Date(iso);
    const today = d.toDateString() === new Date().toDateString();
    const time = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });
    return today ? time : `${d.toLocaleDateString([], { day: 'numeric', month: 'short' })} ${time}`;
}

export function SeverityBadge({ value }: { value: number }) {
    const s = severityOf(value);
    return (
        <span title={`${s.label} (${value})`} className={`inline-block rounded-md px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide ring-1 ${s.cls}`}>
            {s.name}
        </span>
    );
}

/**
 * The syslog message list with its filter bar, shared by the Syslog page and the device page's
 * Syslog tab (`deviceId` fixes the device and hides that filter). Live: the receiver announces
 * new messages over the `map` channel and the list pulls just what's new onto the top, unless
 * paused. Older pages load on demand.
 */
export function SyslogList({ deviceId, initial }: { deviceId?: number; initial?: SyslogFilters }) {
    const qc = useQueryClient();
    const [severity, setSeverity] = useState<number | ''>(initial?.severity ?? '');
    const [facility, setFacility] = useState<number | ''>(initial?.facility ?? '');
    const [range, setRange] = useState<SyslogRange | ''>(initial?.range ?? '24h');
    const [program, setProgram] = useState(initial?.program ?? '');
    const [search, setSearch] = useState(initial?.q ?? '');
    const [device, setDevice] = useState<PickedDevice | null>(null);
    const [unmatched, setUnmatched] = useState(initial?.unmatched ?? false);
    const [sourceIp, setSourceIp] = useState(initial?.sourceIp ?? '');
    const [live, setLive] = useState(true);

    const q = useDebounced(search.trim(), 350);
    const prog = useDebounced(program.trim(), 350);
    const filters: SyslogFilters = useMemo(
        () => ({
            deviceId: deviceId ?? device?.id,
            sourceIp: sourceIp || undefined,
            unmatched: deviceId === undefined && unmatched ? true : undefined,
            severity: severity === '' ? undefined : severity,
            facility: facility === '' ? undefined : facility,
            program: prog || undefined,
            q: q || undefined,
            range: range || undefined,
        }),
        [deviceId, device, sourceIp, unmatched, severity, facility, prog, q, range],
    );

    const { data, isLoading, isError, fetchNextPage, hasNextPage, isFetchingNextPage } = useSyslog(filters);
    const rows = data?.pages.flatMap((p) => p.data) ?? [];

    // Live updates: coalesce the receiver's notices into one pull every LIVE_PULL_MS.
    const filtersRef = useRef(filters);
    filtersRef.current = filters;
    useEffect(() => {
        if (!live) return;
        const channel = echo.private('map');
        let timer: ReturnType<typeof setTimeout> | null = null;
        const onNew = () => {
            if (timer !== null) return;
            timer = setTimeout(() => {
                timer = null;
                void pullNewer(qc, filtersRef.current);
            }, LIVE_PULL_MS);
        };
        channel.listen('.SyslogReceived', onNew);
        // Catch up on whatever arrived while paused (or before the socket connected).
        void pullNewer(qc, filtersRef.current);
        return () => {
            if (timer !== null) clearTimeout(timer);
            channel.stopListening('.SyslogReceived', onNew);
        };
    }, [live, qc]);

    const hasFilters = severity !== '' || facility !== '' || program !== '' || search !== '' || device !== null || unmatched || sourceIp !== '';
    const clear = () => {
        setSeverity('');
        setFacility('');
        setProgram('');
        setSearch('');
        setDevice(null);
        setUnmatched(false);
        setSourceIp('');
    };

    return (
        <div>
            <div className="mb-3 flex flex-wrap items-center gap-2">
                <div className="relative min-w-[12rem] flex-1">
                    <MagnifyingGlass className="pointer-events-none absolute left-2 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-white/30" />
                    <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search messages" aria-label="Search messages" className={inputCls} />
                </div>
                <div className="relative w-36">
                    <input value={program} onChange={(e) => setProgram(e.target.value)} placeholder="Program" aria-label="Program" className={inputCls.replace('pl-7', 'pl-2')} />
                </div>
                {deviceId === undefined && (
                    <div className="w-48">
                        <DevicePicker value={device} onChange={setDevice} placeholder="Any device" noneLabel="Any device" className={pickerCls} />
                    </div>
                )}
                <select value={severity} onChange={(e) => setSeverity(e.target.value === '' ? '' : Number(e.target.value))} aria-label="Severity" className={selectCls}>
                    <option value="">Any severity</option>
                    {SEVERITIES.slice(0, 7).map((s) => (
                        <option key={s.value} value={s.value}>
                            {s.value === 0 ? s.label : `${s.label} and worse`}
                        </option>
                    ))}
                </select>
                <select value={facility} onChange={(e) => setFacility(e.target.value === '' ? '' : Number(e.target.value))} aria-label="Facility" className={selectCls}>
                    <option value="">Any facility</option>
                    {FACILITIES.map((f, i) => (
                        <option key={f} value={i}>
                            {f}
                        </option>
                    ))}
                </select>
                <select value={range} onChange={(e) => setRange(e.target.value as SyslogRange | '')} aria-label="Time range" className={selectCls}>
                    {RANGES.map((r) => (
                        <option key={r.value} value={r.value}>
                            {r.label}
                        </option>
                    ))}
                </select>
                {deviceId === undefined && (
                    <label className="flex cursor-pointer items-center gap-1.5 text-xs text-white/55">
                        <input type="checkbox" checked={unmatched} onChange={(e) => setUnmatched(e.target.checked)} className="accent-emerald-400" />
                        Unmatched only
                    </label>
                )}
                {sourceIp && (
                    <button onClick={() => setSourceIp('')} className="rounded-full bg-white/10 px-2.5 py-1 text-[11px] text-white/80 ring-1 ring-white/15" title="Stop filtering by sender">
                        Sender {sourceIp} ✕
                    </button>
                )}
                {hasFilters && (
                    <button onClick={clear} className="text-xs text-white/45 underline-offset-2 hover:text-white/80 hover:underline">
                        Clear
                    </button>
                )}
                <button
                    onClick={() => setLive((v) => !v)}
                    aria-pressed={live}
                    title={live ? 'New messages appear as they arrive. Click to pause.' : 'Paused. Click to resume live updates.'}
                    className={`ml-auto flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium ring-1 transition-colors ${
                        live ? 'bg-emerald-500/10 text-emerald-300 ring-emerald-400/30' : 'bg-white/5 text-white/55 ring-white/10'
                    }`}
                >
                    {live ? <Pause weight="bold" className="h-3 w-3" /> : <Play weight="bold" className="h-3 w-3" />}
                    {live ? 'Live' : 'Paused'}
                </button>
            </div>

            {isLoading ? (
                <p className="px-1 text-sm text-white/40">Loading...</p>
            ) : isError ? (
                <p className="px-1 text-sm text-rose-300">Couldn't load syslog.</p>
            ) : rows.length === 0 ? (
                <div className="grid place-items-center rounded-2xl bg-white/[0.02] py-16 text-center ring-1 ring-white/[0.06]">
                    <p className="text-sm text-white/45">{hasFilters ? 'No messages match these filters.' : 'No syslog received in this time range.'}</p>
                </div>
            ) : (
                <>
                    <div className="overflow-x-auto rounded-2xl ring-1 ring-white/[0.06]">
                        <table className="w-full min-w-[48rem] text-left text-sm">
                            <thead className="bg-white/[0.03] text-[11px] uppercase tracking-wide text-white/40">
                                <tr>
                                    <th className="px-3 py-2.5 font-medium">Time</th>
                                    {deviceId === undefined && <th className="px-3 py-2.5 font-medium">Device / sender</th>}
                                    <th className="px-3 py-2.5 font-medium">Severity</th>
                                    <th className="px-3 py-2.5 font-medium">Facility</th>
                                    <th className="px-3 py-2.5 font-medium">Program</th>
                                    <th className="px-3 py-2.5 font-medium">Message</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-white/[0.04]">
                                {rows.map((m) => (
                                    <tr key={m.id} className="align-top hover:bg-white/[0.02]">
                                        <td className="whitespace-nowrap px-3 py-2 font-mono text-xs tabular-nums text-white/55" title={`${new Date(m.received_at).toLocaleString()} (${relativeTime(m.received_at)})`}>
                                            {fmtTime(m.received_at)}
                                        </td>
                                        {deviceId === undefined && (
                                            <td className="whitespace-nowrap px-3 py-2 text-xs">
                                                {m.device_id !== null ? (
                                                    <button onClick={() => openDevicePage(m.device_id as number)} className="font-medium text-white/85 hover:text-emerald-300 hover:underline">
                                                        {m.device_name ?? `device ${m.device_id}`}
                                                    </button>
                                                ) : (
                                                    <span className="text-white/40">unmatched</span>
                                                )}
                                                <button
                                                    onClick={() => setSourceIp(m.source_ip)}
                                                    title="Only this sender"
                                                    className="block font-mono text-[11px] text-white/35 hover:text-white/70"
                                                >
                                                    {m.source_ip}
                                                    {m.hostname && m.hostname !== m.source_ip ? ` · ${m.hostname}` : ''}
                                                </button>
                                            </td>
                                        )}
                                        <td className="px-3 py-2">
                                            <SeverityBadge value={m.severity} />
                                        </td>
                                        <td className="whitespace-nowrap px-3 py-2 text-xs text-white/50">{facilityName(m.facility)}</td>
                                        <td className="max-w-[12rem] truncate px-3 py-2 font-mono text-xs text-white/60" title={m.program ?? undefined}>
                                            {m.program ?? '–'}
                                        </td>
                                        <td className="whitespace-pre-wrap px-3 py-2 font-mono text-xs text-white/80 [overflow-wrap:anywhere]">{m.message}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <div className="mt-3 flex items-center justify-between px-1 text-xs text-white/40">
                        <span>
                            {rows.length.toLocaleString()} message{rows.length === 1 ? '' : 's'} shown
                        </span>
                        {hasNextPage && (
                            <button
                                onClick={() => void fetchNextPage()}
                                disabled={isFetchingNextPage}
                                className="rounded-full bg-white/5 px-3 py-1 text-white/70 ring-1 ring-white/10 transition hover:bg-white/10 disabled:opacity-50"
                            >
                                {isFetchingNextPage ? 'Loading...' : 'Load older'}
                            </button>
                        )}
                    </div>
                </>
            )}
        </div>
    );
}
