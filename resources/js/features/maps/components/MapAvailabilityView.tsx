import { Fragment, useEffect, useMemo, useRef, useState, type MouseEvent, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { ArrowLeft, Funnel, X } from '@phosphor-icons/react';
import { availabilityMapIdFromPath, mapPath, navigateTo } from '../../../lib/shellStore';
import { displayName } from '../../../lib/deviceName';
import { useMediaQuery } from '../../../lib/useMediaQuery';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { EVENT_RANGES, type EventRange } from '../../device-page/api/devicePage';
import { openDevicePage, setQuery, useLocationHref } from '../../device-page/lib/location';
import { readEventsPrefs, writeEventsPrefs } from '../../device-page/lib/eventsPrefs';
import { fmtDuration, fmtStamp } from '../../device-page/lib/format';
import { Axis, useScale, useTicks, useWidth } from '../../device-page/components/eventsChart';
import { DeviceTypeFilter } from '../../outages/components/DeviceTypeFilter';
import { DEVICE_TYPE_OPTIONS } from '../../outages/lib/outagePrefs';
import { useMapAvailability, type MapAvailability, type MapAvailabilityDevice, type MapAvailabilityOutage, type MapAvailabilityReboot } from '../api/mapAvailability';
import {
    REBOOT_HINTS,
    SORTS,
    filterDevices,
    fmtUptime,
    isFull,
    readAvailabilityPrefs,
    sortDevices,
    uptimeTone,
    worstFirst,
    writeAvailabilityPrefs,
    type AvailabilityPrefs,
} from '../lib/availabilityList';
import { LEGEND, RebootDot, RebootLane, UptimeStrip } from './UptimeStrip';

/**
 * The availability report for a map (/maps/{id}-{slug}/availability): every device on the map,
 * each with its availability strip on one shared time axis, its uptime, downtime and outage count,
 * worst first. The same picture as the device page's Events tab strip, for a whole map at once.
 *
 * The range and "Include sub-maps" are in the URL, so a copied link opens the same report; the
 * sort, type filter and "Hide 100% uptime" are kept per browser. A phone gets cards instead of
 * the table, tapping a card opens its outages in a sheet, and the filters move into a sheet too.
 */

export const RANGE_WORDS: Record<EventRange, string> = { '12h': '12 hours', '24h': '24 hours', '7d': '7 days', '30d': '30 days', '90d': '90 days' };

const pill = (on: boolean) =>
    `rounded-full px-3 py-1 text-xs font-medium transition-colors duration-200 ${on ? 'bg-white/10 text-white/90 ring-1 ring-white/15' : 'text-white/50 hover:text-white/80'}`;

const ctl = 'rounded-full bg-white/[0.04] px-3 py-1.5 text-xs text-white/75 ring-1 ring-white/10 transition-colors hover:bg-white/[0.07]';

/** Open a device's Events tab at this report's range (the tab keeps its range per browser). */
export function openEvents(deviceId: number, range: EventRange) {
    writeEventsPrefs({ ...readEventsPrefs(), range });
    openDevicePage(deviceId, null, new URLSearchParams({ tab: 'events' }));
}

export function MapAvailabilityView() {
    const href = useLocationHref();
    const url = new URL(href, window.location.origin);
    const mapId = availabilityMapIdFromPath(url.pathname);
    const range: EventRange = (EVENT_RANGES as readonly string[]).includes(url.searchParams.get('range') ?? '') ? (url.searchParams.get('range') as EventRange) : '7d';
    const submaps = url.searchParams.get('submaps') === '1';

    const [prefs, setPrefsState] = useState<AvailabilityPrefs>(readAvailabilityPrefs);
    const setPrefs = (patch: Partial<AvailabilityPrefs>) =>
        setPrefsState((p) => {
            const next = { ...p, ...patch };
            writeAvailabilityPrefs(next);
            return next;
        });
    // By sub-map means nothing without the sub-maps: fall back to worst first while they're off.
    const sort = prefs.sort === 'submap' && !submaps ? 'worst' : prefs.sort;

    const { data, isLoading, isError, isFetching } = useMapAvailability(mapId, range, submaps);
    const phone = useMediaQuery('(max-width: 639px)');
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [sheet, setSheet] = useState<MapAvailabilityDevice | null>(null);

    const shown = useMemo(() => (data ? sortDevices(filterDevices(data.devices, prefs), sort) : []), [data, prefs, sort]);
    const hiddenFull = data && prefs.hideFull ? data.devices.filter(isFull).length : 0;

    useEffect(() => {
        document.title = data ? `Availability - ${data.map.name}` : 'Availability';
    }, [data]);

    const mapName = data?.map.name;
    const back = () => mapId !== null && navigateTo(mapPath(mapId, mapName));

    if (mapId === null || isError) {
        return (
            <div className="grid h-full place-items-center p-6 text-center">
                <div>
                    <p className="text-sm text-white/70">This map doesn't exist, or it isn't one you can see.</p>
                    <button type="button" onClick={() => navigateTo('/')} className="mt-3 text-sm text-emerald-300 hover:underline">
                        Go to the map
                    </button>
                </div>
            </div>
        );
    }

    const controls = (
        <>
            <div className="flex items-center gap-0.5 rounded-full bg-white/5 p-0.5 ring-1 ring-white/10" role="group" aria-label="Range">
                {EVENT_RANGES.map((r) => (
                    <button key={r} type="button" onClick={() => setQuery({ range: r === '7d' ? null : r })} aria-pressed={r === range} className={pill(r === range)}>
                        {r}
                    </button>
                ))}
            </div>
        </>
    );

    return (
        <div className="h-full overflow-y-auto">
            <div className="flex flex-col gap-4 px-4 py-5 sm:px-6">
                <header className="flex flex-wrap items-end justify-between gap-3">
                    <div className="min-w-0">
                        <button type="button" onClick={back} className="flex max-w-full items-center gap-1.5 truncate text-xs text-white/50 hover:text-white/80">
                            <ArrowLeft className="h-3.5 w-3.5 shrink-0" />
                            <span className="truncate">{mapName ?? 'Map'}</span>
                        </button>
                        <h1 className="mt-1 text-xl font-semibold tracking-tight text-white">
                            Availability
                            <span className="ml-2 text-sm font-normal text-white/45">last {RANGE_WORDS[range]}</span>
                        </h1>
                    </div>
                    {phone ? (
                        <button type="button" onClick={() => setFiltersOpen(true)} className={`${ctl} flex min-h-[40px] items-center gap-1.5`}>
                            <Funnel className="h-4 w-4" /> Filters
                        </button>
                    ) : (
                        <button type="button" onClick={back} className="rounded-full bg-emerald-500/15 px-3.5 py-1.5 text-xs font-medium text-emerald-300 ring-1 ring-emerald-400/25 hover:bg-emerald-500/20">
                            Back to the map
                        </button>
                    )}
                </header>

                <div className="flex flex-wrap items-center gap-2.5">
                    {controls}
                    {!phone && (
                        <>
                            <label className="flex items-center gap-1.5 text-xs text-white/70">
                                <input type="checkbox" checked={submaps} onChange={(e) => setQuery({ submaps: e.target.checked ? '1' : null })} className="accent-emerald-500" />
                                Include sub-maps
                            </label>
                            <DeviceTypeFilter value={prefs.types} onChange={(types) => setPrefs({ types })} className={ctl} />
                            <label className="flex items-center gap-1.5 text-xs text-white/70">
                                <input type="checkbox" checked={prefs.hideFull} onChange={(e) => setPrefs({ hideFull: e.target.checked })} className="accent-emerald-500" />
                                Hide 100% uptime
                            </label>
                            <label className="ml-auto flex items-center gap-2 text-xs text-white/50">
                                Sort
                                <select value={sort} onChange={(e) => setPrefs({ sort: e.target.value as AvailabilityPrefs['sort'] })} className={`${ctl} pr-2`}>
                                    {SORTS.map((s) => (
                                        <option key={s.value} value={s.value} disabled={s.value === 'submap' && !submaps}>
                                            {s.label}
                                            {s.value === 'submap' && !submaps ? ' (include sub-maps first)' : ''}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        </>
                    )}
                    {isFetching && !isLoading && <span className="text-[11px] text-white/35">Updating...</span>}
                </div>

                {isLoading || !data ? (
                    <p className="py-10 text-center text-sm text-white/45">Loading the report...</p>
                ) : (
                    <>
                        <Summary data={data} />
                        <div className="flex flex-wrap gap-x-4 gap-y-1.5 text-[11px] text-white/60">
                            {LEGEND.map((l) => (
                                <span key={l.key} className="flex items-center gap-1.5">
                                    <span aria-hidden className={`h-2.5 w-2.5 rounded-[2px] ${l.swatch}`} />
                                    {l.label}
                                </span>
                            ))}
                            <span className="flex items-center gap-1.5">
                                <RebootDot estimated={false} /> Reboot
                            </span>
                            <span className="flex items-center gap-1.5">
                                <RebootDot estimated /> Last boot (worked out from uptime)
                            </span>
                        </div>
                        {data.kept_from && (
                            <p className="text-[11px] text-white/45">
                                Outages are kept for {data.retention_days} days, so the time before {fmtStamp(Date.parse(data.kept_from))} isn't measured.
                            </p>
                        )}
                        <p className="text-[11px] text-white/45">
                            Reboots come from uptime polling (SNMP, the RouterOS API or an agent); devices that are only pinged show none.
                        </p>
                        {shown.length === 0 ? (
                            <p className="rounded-2xl bg-white/[0.02] py-10 text-center text-sm text-white/45 ring-1 ring-white/[0.06]">
                                {data.devices.length === 0 ? 'No devices on this map' + (submaps ? ' or its sub-maps.' : '.') : 'No devices match these filters.'}
                            </p>
                        ) : phone ? (
                            <Cards data={data} devices={shown} onOpen={setSheet} />
                        ) : (
                            <Table data={data} devices={shown} grouped={sort === 'submap'} />
                        )}
                        <p className="text-[11px] text-white/40">
                            Showing {shown.length} of {data.devices.length} devices.
                            {hiddenFull > 0 && ` ${hiddenFull} at 100% are hidden.`}
                        </p>
                    </>
                )}
            </div>

            {phone && filtersOpen && (
                <Sheet title="Filters" onClose={() => setFiltersOpen(false)}>
                    <p className="mb-1.5 mt-1 text-[11px] uppercase tracking-wider text-white/45">Sort</p>
                    {SORTS.map((s) => {
                        const off = s.value === 'submap' && !submaps;
                        return (
                            <button
                                key={s.value}
                                type="button"
                                disabled={off}
                                onClick={() => setPrefs({ sort: s.value })}
                                className={`flex min-h-[44px] w-full items-center justify-between rounded-lg px-3 text-left text-sm ${sort === s.value ? 'bg-emerald-500/10 text-white' : 'text-white/80'} disabled:text-white/35`}
                            >
                                {s.label}
                                {off && <span className="text-xs text-white/40">Include sub-maps first</span>}
                                {sort === s.value && <span className="text-xs text-emerald-300">Selected</span>}
                            </button>
                        );
                    })}
                    <p className="mb-1.5 mt-4 text-[11px] uppercase tracking-wider text-white/45">Device type</p>
                    <div className="flex flex-wrap gap-2">
                        {DEVICE_TYPE_OPTIONS.map((o) => {
                            const on = prefs.types.includes(o.value);
                            return (
                                <button
                                    key={o.value}
                                    type="button"
                                    aria-pressed={on}
                                    onClick={() => setPrefs({ types: on ? prefs.types.filter((t) => t !== o.value) : [...prefs.types, o.value] })}
                                    className={`min-h-[38px] rounded-full px-3.5 text-sm ring-1 ${on ? 'bg-emerald-500/15 text-emerald-200 ring-emerald-400/30' : 'text-white/70 ring-white/15'}`}
                                >
                                    {o.label}
                                </button>
                            );
                        })}
                    </div>
                    <label className="mt-4 flex min-h-[46px] items-center justify-between text-sm text-white/80">
                        Include sub-maps
                        <input type="checkbox" checked={submaps} onChange={(e) => setQuery({ submaps: e.target.checked ? '1' : null })} className="h-5 w-5 accent-emerald-500" />
                    </label>
                    <label className="flex min-h-[46px] items-center justify-between text-sm text-white/80">
                        Hide 100% uptime
                        <input type="checkbox" checked={prefs.hideFull} onChange={(e) => setPrefs({ hideFull: e.target.checked })} className="h-5 w-5 accent-emerald-500" />
                    </label>
                    <div className="mt-3 flex gap-2.5">
                        <button type="button" onClick={() => setPrefs({ sort: 'worst', types: [], hideFull: false })} className="min-h-[46px] flex-1 rounded-xl bg-white/[0.06] text-sm text-white/75">
                            Reset
                        </button>
                        <button type="button" onClick={() => setFiltersOpen(false)} className="min-h-[46px] flex-[2] rounded-xl bg-emerald-500/20 text-sm font-medium text-emerald-200">
                            Show {data ? filterDevices(data.devices, prefs).length : ''} devices
                        </button>
                    </div>
                </Sheet>
            )}

            {phone && sheet && data && <DeviceSheet data={data} device={sheet} onClose={() => setSheet(null)} />}
        </div>
    );
}

export function Tile({ label, value, note, tone = 'text-white' }: { label: string; value: ReactNode; note?: ReactNode; tone?: string }) {
    return (
        <div className="rounded-2xl bg-white/[0.02] px-4 py-3 ring-1 ring-white/[0.06]">
            <p className="text-[10px] font-medium uppercase tracking-wider text-white/45">{label}</p>
            <p className={`mt-1 text-xl font-semibold tabular-nums sm:text-2xl ${tone}`}>{value}</p>
            {note && <p className="mt-0.5 text-[11px] text-white/45">{note}</p>}
        </div>
    );
}

function Summary({ data }: { data: MapAvailability }) {
    const s = data.summary;
    const downNow = data.devices.filter((d) => d.down_now).sort(worstFirst);
    return (
        <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
            <Tile
                label="Map uptime"
                value={fmtUptime(s.avg_uptime_pct)}
                tone={uptimeTone(s.avg_uptime_pct)}
                note={
                    <span title="The share of the range when every monitored device was up at once">
                        average of {s.monitored} devices{s.all_up_pct !== null && `; all up ${fmtUptime(s.all_up_pct)} of the time`}
                    </span>
                }
            />
            <Tile
                label="Devices with downtime"
                value={
                    <>
                        {s.with_downtime} <span className="text-sm font-normal text-white/45">of {s.devices}</span>
                    </>
                }
                note={s.devices > s.monitored ? `${s.devices - s.monitored} not monitored` : undefined}
            />
            <Tile label="Outages" value={s.outages} note={s.parent_outages > 0 ? `${s.parent_outages} of them parent down` : undefined} />
            <Tile
                label="Down now"
                value={s.down_now}
                tone={s.down_now > 0 ? 'text-rose-300' : 'text-white'}
                note={downNow.length > 0 ? downNow.slice(0, 2).map((d) => displayName(d)).join(', ') + (downNow.length > 2 ? ` and ${downNow.length - 2} more` : '') : undefined}
            />
        </div>
    );
}

export type Hover = { name: string; x: number; y: number } & ({ kind: 'outage'; outage: MapAvailabilityOutage } | { kind: 'reboot'; reboot: MapAvailabilityReboot });

function Table({ data, devices, grouped }: { data: MapAvailability; devices: MapAvailabilityDevice[]; grouped: boolean }) {
    const from = Date.parse(data.from);
    const to = Date.parse(data.to);
    const axisRef = useRef<HTMLTableCellElement>(null);
    const width = useWidth(axisRef, [data.range]);
    const scale = useScale(data.from, data.to);
    const ticks = useTicks(data.range, scale.from, scale.to, width);
    const [hover, setHover] = useState<Hover | null>(null);
    const mapNames = useMemo(() => new Map(data.maps.map((m) => [m.id, m.name ?? `Map ${m.id}`])), [data.maps]);

    const groups = useMemo(() => {
        if (!grouped) return [{ key: 'all', title: null as string | null, list: devices }];
        const by = new Map<number, MapAvailabilityDevice[]>();
        for (const d of devices) by.set(d.branch_map_id, [...(by.get(d.branch_map_id) ?? []), d]);
        return [...by.entries()]
            .sort(([a], [b]) => (a === data.map.id ? -1 : b === data.map.id ? 1 : (mapNames.get(a) ?? '').localeCompare(mapNames.get(b) ?? '')))
            .map(([id, list]) => {
                const measured = list.filter((d) => d.uptime_pct !== null);
                const avg = measured.length ? measured.reduce((n, d) => n + (d.uptime_pct ?? 0), 0) / measured.length : null;
                return { key: String(id), title: `${mapNames.get(id) ?? 'Map'} - ${fmtUptime(avg === null ? null : Math.round(avg * 100) / 100)}`, list };
            });
    }, [grouped, devices, data.map.id, mapNames]);

    const onHover = (d: MapAvailabilityDevice) => (o: MapAvailabilityOutage | null, e: MouseEvent) =>
        setHover(o ? { kind: 'outage', outage: o, name: displayName(d), x: e.clientX, y: e.clientY } : null);
    const onReboot = (d: MapAvailabilityDevice) => (r: MapAvailabilityReboot | null, e: MouseEvent) =>
        setHover(r ? { kind: 'reboot', reboot: r, name: displayName(d), x: e.clientX, y: e.clientY } : null);

    return (
        <div className="overflow-x-auto rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
            <table className="w-full min-w-[760px] table-fixed border-separate border-spacing-0 text-xs">
                <thead>
                    <tr className="text-left text-[10px] uppercase tracking-wider text-white/45">
                        <th scope="col" className="w-[18rem] border-b border-white/[0.06] px-4 py-2.5 font-medium">Device</th>
                        <th scope="col" ref={axisRef} className="border-b border-white/[0.06] px-0 py-1.5 font-normal normal-case tracking-normal">
                            <Axis list={ticks} pct={scale.pct} />
                        </th>
                        <th scope="col" className="w-24 border-b border-white/[0.06] px-4 py-2.5 text-right font-medium">Uptime</th>
                        <th scope="col" className="w-24 border-b border-white/[0.06] px-4 py-2.5 text-right font-medium">Down</th>
                        <th scope="col" className="w-24 border-b border-white/[0.06] px-4 py-2.5 text-right font-medium">Outages</th>
                    </tr>
                </thead>
                <tbody>
                    {groups.map((g) => (
                        <Fragment key={g.key}>
                            {g.title && (
                                <tr>
                                    <th scope="colgroup" colSpan={5} className="border-b border-white/[0.06] bg-white/[0.02] px-4 py-2 text-left text-[11px] font-semibold text-white/70">
                                        {g.title}
                                    </th>
                                </tr>
                            )}
                            {g.list.map((d) => (
                                <DeviceRow key={d.id} data={data} d={d} mapNames={mapNames} from={from} to={to} onHover={onHover(d)} onReboot={onReboot(d)} />
                            ))}
                        </Fragment>
                    ))}
                </tbody>
            </table>
            {hover && <HoverTip hover={hover} />}
        </div>
    );
}

/**
 * One device's row in the report's table: name, reboot lane and strip, uptime, downtime, outages.
 * Shared with the Availability page, which lists an opened map's devices under its lanes.
 */
export function DeviceRow({
    data,
    d,
    mapNames,
    from,
    to,
    onHover,
    onReboot,
    indent = 0,
}: {
    data: MapAvailability;
    d: MapAvailabilityDevice;
    mapNames: Map<number, string>;
    from: number;
    to: number;
    onHover: (o: MapAvailabilityOutage | null, e: MouseEvent) => void;
    onReboot: (r: MapAvailabilityReboot | null, e: MouseEvent) => void;
    indent?: number; // extra left padding in rem, under an opened lane
}) {
    return (
        <tr className="hover:bg-white/[0.02]">
            <th scope="row" className="border-b border-white/[0.04] px-4 py-2 text-left font-normal" style={indent ? { paddingLeft: `${1 + indent}rem` } : undefined}>
                <button
                    type="button"
                    onClick={() => openDevicePage(d.id)}
                    title={`${displayName(d)}${data.submaps && d.map_id !== data.map.id ? ` (${mapNames.get(d.map_id) ?? ''})` : ''}`}
                    className="flex min-w-0 max-w-full items-center gap-2 text-left"
                >
                    <DeviceTypeBadge type={d.device_type ?? 'unknown'} className="h-6 w-7 shrink-0" />
                    <span className="min-w-0">
                        <span className="flex items-center gap-1.5 truncate text-[13px] text-white/85 hover:text-white">
                            {d.down_now && <span aria-label="Down now" className="h-2 w-2 shrink-0 rounded-full bg-rose-500" />}
                            <span className="truncate">{displayName(d)}</span>
                        </span>
                        <span className="block truncate font-mono text-[10px] text-white/40">
                            {d.mgmt_ip ?? 'no address'}
                            {data.submaps && d.map_id !== data.map.id && ` - ${mapNames.get(d.map_id) ?? ''}`}
                        </span>
                    </span>
                </button>
            </th>
            <td className="border-b border-white/[0.04] px-0 py-2">
                <button
                    type="button"
                    onClick={() => openEvents(d.id, data.range)}
                    aria-label={`${displayName(d)}: ${d.monitored ? `${fmtUptime(d.uptime_pct)} up` : 'not monitored'}${d.reboot_count > 0 ? `, ${d.reboot_count} reboot${d.reboot_count === 1 ? '' : 's'}` : ''}. Open its events`}
                    title={d.monitored ? undefined : 'Not monitored'}
                    className="relative block w-full"
                >
                    <UptimeStrip device={d} from={from} to={to} buckets={data.bucket_count} onHover={onHover} />
                    {d.reboots.length > 0 && <RebootLane device={d} from={from} to={to} onHover={onReboot} />}
                    {!d.monitored && <span className="pointer-events-none absolute inset-0 grid place-items-center text-[10px] text-white/45">Not monitored</span>}
                </button>
            </td>
            <td className={`border-b border-white/[0.04] px-4 py-2 text-right font-medium tabular-nums ${uptimeTone(d.uptime_pct)}`}>{fmtUptime(d.uptime_pct)}</td>
            <td className="border-b border-white/[0.04] px-4 py-2 text-right tabular-nums text-white/65">{d.down_s > 0 ? fmtDuration(d.down_s) : '-'}</td>
            <td className="border-b border-white/[0.04] px-4 py-2 text-right tabular-nums text-white/65">
                {d.outage_count > 0 ? d.outage_count : '-'}
            </td>
        </tr>
    );
}

export function HoverTip({ hover }: { hover: Hover }) {
    const left = Math.min(hover.x + 14, window.innerWidth - 270);
    const top = Math.min(hover.y + 14, window.innerHeight - 120);
    return createPortal(
        <div role="tooltip" className="pointer-events-none fixed z-50 w-64 rounded-xl bg-[var(--color-surface-2)] px-3 py-2 text-[11px] leading-relaxed text-white/85 shadow-lg ring-1 ring-white/15" style={{ left, top }}>
            {hover.kind === 'outage' ? (
                <>
                    <p className="font-semibold">
                        {hover.name} - {hover.outage.parent ? 'parent down' : 'down'}
                    </p>
                    <p className="font-mono text-white/55">
                        {fmtStamp(Date.parse(hover.outage.started_at))}
                        {hover.outage.ended_at ? ` - ${fmtStamp(Date.parse(hover.outage.ended_at))}` : ' - still down'}
                    </p>
                    <p className="text-white/55">
                        {fmtDuration(hover.outage.duration_s)}
                        {hover.outage.open ? ' so far' : ''}
                        {hover.outage.cause ? ` - ${hover.outage.cause}` : ''}
                    </p>
                    <p className="mt-0.5 text-emerald-300/90">Click to open its events</p>
                </>
            ) : (
                <RebootText name={hover.name} reboot={hover.reboot} />
            )}
        </div>,
        document.body,
    );
}

/** A reboot in words: when, how long it had been up (or that it's worked out from uptime), and what it likely was. */
function RebootText({ name, reboot }: { name?: string; reboot: MapAvailabilityReboot }) {
    return (
        <>
            <p className="font-semibold">
                {name ? `${name} ` : ''}
                {reboot.estimated ? 'last booted' : 'rebooted'}
            </p>
            <p className="font-mono text-white/55">
                {reboot.estimated ? 'about ' : ''}
                {fmtStamp(Date.parse(reboot.at))}
                {reboot.previous_uptime_s !== null && <span className="font-sans"> - had been up {fmtDuration(reboot.previous_uptime_s)}</span>}
            </p>
            {reboot.estimated ? (
                <p className="text-white/55">
                    {reboot.os_version ? `Running ${reboot.os_version}. ` : ''}Worked out from its uptime: the poller didn't catch this reboot as it happened, so the time is approximate.
                </p>
            ) : (
                <p className={reboot.hint === 'silent' ? 'text-amber-200/90' : 'text-white/55'}>{REBOOT_HINTS[reboot.hint]}</p>
            )}
        </>
    );
}

export function Cards({ data, devices, onOpen }: { data: MapAvailability; devices: MapAvailabilityDevice[]; onOpen: (d: MapAvailabilityDevice) => void }) {
    const from = Date.parse(data.from);
    const to = Date.parse(data.to);
    const mid = from + (to - from) / 2;
    const day = (t: number) => (data.range === '12h' || data.range === '24h' ? new Date(t).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : new Date(t).toLocaleDateString([], { month: 'short', day: 'numeric' }));
    return (
        <div className="flex flex-col gap-2">
            <div className="flex justify-between px-1 text-[10px] text-white/45">
                <span>{day(from)}</span>
                <span>{day(mid)}</span>
                <span>now</span>
            </div>
            {devices.map((d) => (
                <button key={d.id} type="button" onClick={() => onOpen(d)} className="rounded-xl bg-white/[0.02] px-3 py-2.5 text-left ring-1 ring-white/[0.06] active:bg-white/[0.04]">
                    <span className="flex items-baseline justify-between gap-2">
                        <span className="flex min-w-0 items-center gap-1.5 text-sm text-white/90">
                            {d.down_now && <span aria-label="Down now" className="h-2 w-2 shrink-0 rounded-full bg-rose-500" />}
                            <span className="truncate">{displayName(d)}</span>
                        </span>
                        <span className={`text-sm font-semibold tabular-nums ${uptimeTone(d.uptime_pct)}`}>{d.monitored ? fmtUptime(d.uptime_pct) : 'Not monitored'}</span>
                    </span>
                    <span className="relative mb-1.5 mt-2 block">
                        <UptimeStrip device={d} from={from} to={to} buckets={data.bucket_count} height={14} />
                        {d.reboots.length > 0 && <RebootLane device={d} from={from} to={to} />}
                    </span>
                    <span className="block text-[11px] text-white/45">
                        {DEVICE_TYPE_OPTIONS.find((o) => o.value === (d.device_type ?? 'unknown'))?.label ?? 'Unknown'}
                        {d.down_s > 0 && ` - ${fmtDuration(d.down_s)} down`}
                        {d.outage_count > 0 && ` - ${d.outage_count} outage${d.outage_count === 1 ? '' : 's'}`}
                        {d.reboot_count > 0 && ` - ${d.reboot_count} reboot${d.reboot_count === 1 ? '' : 's'}`}
                    </span>
                </button>
            ))}
        </div>
    );
}

/** A sheet from the bottom of the screen (phones). Esc and the backdrop close it. */
export function Sheet({ title, onClose, children }: { title: ReactNode; onClose: () => void; children: ReactNode }) {
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') onClose();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);
    return createPortal(
        <div className="fixed inset-0 z-50">
            <div className="absolute inset-0 bg-black/55" onClick={onClose} />
            <div role="dialog" aria-modal className="absolute inset-x-0 bottom-0 max-h-[88vh] overflow-y-auto rounded-t-2xl bg-surface px-4 pb-6 pt-2.5 ring-1 ring-white/10">
                <div aria-hidden className="mx-auto mb-3 h-1 w-10 rounded-full bg-white/25" />
                <div className="mb-1 flex items-start justify-between gap-3">
                    <div className="min-w-0 text-base font-semibold text-white">{title}</div>
                    <button type="button" onClick={onClose} aria-label="Close" className="rounded-lg p-1.5 text-white/50 hover:text-white/85">
                        <X className="h-4 w-4" />
                    </button>
                </div>
                {children}
            </div>
        </div>,
        document.body,
    );
}

export function DeviceSheet({ data, device, onClose }: { data: MapAvailability; device: MapAvailabilityDevice; onClose: () => void }) {
    const from = Date.parse(data.from);
    const to = Date.parse(data.to);
    // Outages and reboots together, newest first.
    const items = [
        ...device.outages.map((o) => ({ t: Date.parse(o.started_at), key: `o${o.id}`, outage: o, reboot: null })),
        ...device.reboots.map((r) => ({ t: Date.parse(r.at), key: `r${r.at}${r.estimated}`, outage: null, reboot: r })),
    ].sort((a, b) => b.t - a.t);
    const counts = [
        device.monitored ? `${device.outage_count} outage${device.outage_count === 1 ? '' : 's'}` : 'Not monitored',
        device.reboot_count > 0 ? `${device.reboot_count} reboot${device.reboot_count === 1 ? '' : 's'}` : null,
        device.down_s > 0 ? `${fmtDuration(device.down_s)} down` : null,
    ].filter(Boolean);
    return (
        <Sheet
            onClose={onClose}
            title={
                <span className="flex items-baseline justify-between gap-3">
                    <span className="truncate">{displayName(device)}</span>
                    <span className={`tabular-nums ${uptimeTone(device.uptime_pct)}`}>{device.monitored ? fmtUptime(device.uptime_pct) : ''}</span>
                </span>
            }
        >
            <p className="mb-3 text-xs text-white/45">
                {DEVICE_TYPE_OPTIONS.find((o) => o.value === (device.device_type ?? 'unknown'))?.label ?? 'Unknown'}
                {device.mgmt_ip && ` - ${device.mgmt_ip}`} - last {RANGE_WORDS[data.range]}
            </p>
            <div className="relative">
                <UptimeStrip device={device} from={from} to={to} buckets={data.bucket_count} height={20} />
                {device.reboots.length > 0 && <RebootLane device={device} from={from} to={to} />}
            </div>
            <p className="mb-1 mt-4 text-[11px] uppercase tracking-wider text-white/45">{counts.join(' - ')}</p>
            {items.length > 0 && (
                <ul className="divide-y divide-white/[0.06]">
                    {items.map((it) =>
                        it.outage ? (
                            <li key={it.key} className="flex items-center gap-2.5 py-2.5 text-sm">
                                <span aria-hidden className={`h-2.5 w-2.5 shrink-0 rounded-[2px] ${it.outage.parent ? 'bg-amber-400' : 'bg-rose-500'}`} />
                                <span className="flex-1 text-white/85">
                                    {fmtStamp(Date.parse(it.outage.started_at))}
                                    {it.outage.ended_at ? '' : ' - still down'}
                                </span>
                                <span className="shrink-0 text-right text-white/55">
                                    {fmtDuration(it.outage.duration_s)}
                                    {it.outage.parent ? ' - parent down' : ''}
                                </span>
                            </li>
                        ) : it.reboot ? (
                            <li key={it.key} className="flex items-start gap-2.5 py-2.5 text-sm">
                                <RebootDot estimated={it.reboot.estimated} className="mt-1.5 shrink-0" />
                                <span className="flex-1">
                                    <span className="block text-white/85">
                                        {it.reboot.estimated ? `About ${fmtStamp(it.t)} last booted` : `${fmtStamp(it.t)} rebooted`}
                                    </span>
                                    <span className={`block text-[11px] ${!it.reboot.estimated && it.reboot.hint === 'silent' ? 'text-amber-200/90' : 'text-white/45'}`}>
                                        {it.reboot.estimated ? 'Worked out from its uptime' : REBOOT_HINTS[it.reboot.hint]}
                                    </span>
                                </span>
                                {it.reboot.previous_uptime_s !== null && <span className="shrink-0 text-white/55">up {fmtDuration(it.reboot.previous_uptime_s)}</span>}
                            </li>
                        ) : null,
                    )}
                </ul>
            )}
            <div className="mt-4 flex gap-2.5">
                <button type="button" onClick={onClose} className="min-h-[46px] flex-1 rounded-xl bg-white/[0.06] text-sm text-white/75">
                    Close
                </button>
                <button type="button" onClick={() => openEvents(device.id, data.range)} className="min-h-[46px] flex-[2] rounded-xl bg-emerald-500/20 text-sm font-medium text-emerald-200">
                    Open events
                </button>
            </div>
        </Sheet>
    );
}
