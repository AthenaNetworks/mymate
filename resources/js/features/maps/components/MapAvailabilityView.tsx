import { Fragment, useEffect, useMemo, useRef, useState, type MouseEvent, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { CaretRight, Funnel, X } from '@phosphor-icons/react';
import { availabilityMapIdFromPath, mapPath, navigateTo } from '../../../lib/shellStore';
import { displayName } from '../../../lib/deviceName';
import { useMediaQuery } from '../../../lib/useMediaQuery';
import { describeScope } from '../../../lib/scope';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { RANGE_WORDS, inHours, type EventRange } from '../../device-page/api/devicePage';
import { openDevicePage, setQuery, useLocationHref } from '../../device-page/lib/location';
import { readEventsPrefs, writeEventsPrefs } from '../../device-page/lib/eventsPrefs';
import { fmtDuration, fmtStamp } from '../../device-page/lib/format';
import { Axis, useScale, useTicks, useWidth } from '../../device-page/components/eventsChart';
import { DEVICE_TYPE_OPTIONS } from '../../outages/lib/outagePrefs';
import { scopeParam } from '../../availability/api/availability';
import {
    ClearButton,
    FilterDialog,
    FilterRow,
    FiltersSheetBody,
    HideFullToggle,
    LegendNotes,
    PhoneFilterLine,
    RangePills,
    RebootsToggle,
    Segments,
    SortSelect,
    ctl,
    outagesNote,
} from '../../availability/components/AvailabilityControls';
import { REPORT_SUBMAPS, changed, cleared, readPrefs, reportQuery, urlHasPrefs, writePrefs, type AvailabilityPagePrefs } from '../../availability/lib/availabilityPrefs';
import { useMaps } from '../api/maps';
import { useMapAvailability, type MapAvailability, type MapAvailabilityDevice, type MapAvailabilityOutage, type MapAvailabilityReboot } from '../api/mapAvailability';
import { REBOOT_HINTS, SORTS, fmtUptime, hideFullDevices, isFull, sortDevices, uptimeText, uptimeTone, worstFirst } from '../lib/availabilityList';
import { NowMark, RebootDot, RebootLane, UptimeStrip, isMeasured } from './UptimeStrip';

/**
 * The availability report for a map (/maps/{id}-{slug}/availability): every device on the map
 * (and its sub-maps, unless they're off), each with its availability strip on one shared time
 * axis, its uptime, downtime and outage count. The same picture as the device page's Events tab
 * strip, for a whole map at once.
 *
 * Its controls are the Availability page's, laid out the same way, and the choices they share
 * (range, device filter, Reboots, Hide 100% uptime) carry between the two pages. The range,
 * sub-maps and filter are in the URL, so a copied link opens the same report. A phone gets cards
 * instead of the table, tapping a card opens its outages in a sheet, and the controls move into a
 * sheet too.
 */

/** Open a device's Events tab at this report's range (the tab keeps its range per browser). */
export function openEvents(deviceId: number, range: EventRange) {
    writeEventsPrefs({ ...readEventsPrefs(), range });
    openDevicePage(deviceId, null, new URLSearchParams({ tab: 'events' }));
}

/** The choices kept only per browser (the rest are in the URL). */
const pickLocal = (p: AvailabilityPagePrefs) => ({ hideFull: p.hideFull, showReboots: p.showReboots, reportSort: p.reportSort });

export function MapAvailabilityView() {
    const href = useLocationHref();
    const url = new URL(href, window.location.origin);
    const mapId = availabilityMapIdFromPath(url.pathname);
    const fromUrl = readPrefs(url.searchParams);
    const [local, setLocal] = useState(() => pickLocal(fromUrl));
    const prefs: AvailabilityPagePrefs = { ...fromUrl, ...local };

    const update = (patch: Partial<AvailabilityPagePrefs>) => {
        const next = { ...prefs, ...patch };
        writePrefs(next);
        setLocal(pickLocal(next));
        setQuery(reportQuery(next));
    };

    // Opened from the map (no query string): put this browser's choices into the URL, so a copied
    // link opens the same report.
    useEffect(() => {
        const q = reportQuery(prefs);
        if (!urlHasPrefs(url.searchParams) && Object.values(q).some((v) => v !== null)) setQuery(q);
        // only on arrival
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const submaps = prefs.reportSubmaps !== 'off';
    const { data, isLoading, isError, isFetching } = useMapAvailability(mapId, prefs.range, submaps, scopeParam(prefs.scope));
    const { data: maps } = useMaps();
    const phone = useMediaQuery('(max-width: 639px)');
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [editing, setEditing] = useState(false);
    const [sheet, setSheet] = useState<MapAvailabilityDevice | null>(null);

    const shown = useMemo(() => (data ? sortDevices(hideFullDevices(data.devices, prefs.hideFull), prefs.reportSort) : []), [data, prefs.hideFull, prefs.reportSort]);
    const hiddenFull = data && prefs.hideFull ? data.devices.filter(isFull).length : 0;
    const filterText = prefs.scope ? describeScope(prefs.scope, maps) : null;
    const counting = data ? `${data.summary.devices} device${data.summary.devices === 1 ? '' : 's'}` : undefined;

    const mapName = data?.map.name ?? maps?.find((m) => m.id === mapId)?.name;
    useEffect(() => {
        document.title = mapName ? `Availability - ${mapName}` : 'Availability';
    }, [mapName]);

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

    const ranges = <RangePills value={prefs.range} onChange={(range) => update({ range })} />;
    const submapSwitch = <Segments label="Sub-maps" options={REPORT_SUBMAPS} value={prefs.reportSubmaps} onChange={(reportSubmaps) => update({ reportSubmaps })} />;

    return (
        <div className="h-full overflow-y-auto">
            <div className="flex flex-col gap-4 px-4 py-5 sm:px-6">
                <header className="flex flex-wrap items-end justify-between gap-3">
                    <div className="min-w-0">
                        <nav aria-label="Breadcrumb" className="flex min-w-0 items-center gap-1 text-xs text-white/50">
                            <button type="button" onClick={() => navigateTo('/availability')} className="shrink-0 hover:text-white/80">
                                Availability
                            </button>
                            <CaretRight aria-hidden className="h-3 w-3 shrink-0 text-white/30" />
                            <button type="button" onClick={back} title="Open the map" className="truncate hover:text-white/80">
                                {mapName ?? 'Map'}
                            </button>
                        </nav>
                        <h1 className="mt-1 truncate text-xl font-semibold tracking-tight text-white">
                            {mapName ?? 'Map'}
                            <span className="ml-2 text-sm font-normal text-white/45">availability, last {RANGE_WORDS[prefs.range]}</span>
                        </h1>
                    </div>
                    {phone ? (
                        <button type="button" onClick={() => setFiltersOpen(true)} className={`${ctl} flex min-h-[40px] items-center gap-1.5`}>
                            <Funnel className="h-4 w-4" /> Filters{prefs.scope ? ' · 1' : ''}
                        </button>
                    ) : (
                        <div className="flex items-center gap-2.5">
                            {changed(prefs, 'report') && <ClearButton onClick={() => update(cleared(prefs, 'report'))} />}
                            {ranges}
                        </div>
                    )}
                </header>

                {phone ? (
                    <div className="flex flex-col gap-2.5">
                        <div className="flex justify-center">{ranges}</div>
                        {filterText && <PhoneFilterLine filterText={filterText} counting={counting} onClear={() => update({ scope: null })} />}
                    </div>
                ) : (
                    <FilterRow scope={prefs.scope} onScope={(scope) => update({ scope })} onMore={() => setEditing(true)} filterText={filterText} counting={counting}>
                        <span className="flex items-center gap-2 text-xs text-white/50">Sub-maps {submapSwitch}</span>
                        <RebootsToggle on={prefs.showReboots} onChange={(showReboots) => update({ showReboots })} />
                        <HideFullToggle on={prefs.hideFull} onChange={(hideFull) => update({ hideFull })} />
                        <SortSelect options={SORTS} value={prefs.reportSort} onChange={(reportSort) => update({ reportSort })} />
                        {isFetching && !isLoading && <span className="text-[11px] text-white/35">Updating...</span>}
                    </FilterRow>
                )}

                {isLoading || !data ? (
                    <p className="py-10 text-center text-sm text-white/45">Loading the report...</p>
                ) : (
                    <>
                        <Summary data={data} />
                        <LegendNotes reboots={prefs.showReboots} keptFrom={data.kept_from} retentionDays={data.retention_days} />
                        {shown.length === 0 ? (
                            <p className="rounded-2xl bg-white/[0.02] py-10 text-center text-sm text-white/45 ring-1 ring-white/[0.06]">
                                {data.devices.length > 0
                                    ? 'Every device is at 100%.'
                                    : prefs.scope
                                      ? 'No devices here match the filter.'
                                      : 'No devices on this map' + (submaps ? ' or its sub-maps.' : '.')}
                            </p>
                        ) : phone ? (
                            <Cards data={data} devices={shown} onOpen={setSheet} boots={prefs.showReboots} />
                        ) : (
                            <Table data={data} devices={shown} grouped={prefs.reportSubmaps === 'grouped'} boots={prefs.showReboots} />
                        )}
                        <p className="text-[11px] text-white/40">
                            Showing {shown.length} of {data.devices.length} devices{submaps ? ' (sub-maps included)' : ''}.{hiddenFull > 0 && ` ${hiddenFull} at 100% are hidden.`}
                        </p>
                    </>
                )}
            </div>

            {editing && (
                <FilterDialog
                    scope={prefs.scope}
                    onClose={() => setEditing(false)}
                    onApply={(scope) => {
                        update({ scope });
                        setEditing(false);
                    }}
                />
            )}

            {phone && filtersOpen && (
                <Sheet title="Filters" onClose={() => setFiltersOpen(false)}>
                    <FiltersSheetBody
                        scope={prefs.scope}
                        onScope={(scope) => update({ scope })}
                        onMore={() => setEditing(true)}
                        submaps={submapSwitch}
                        sorts={SORTS}
                        sort={prefs.reportSort}
                        onSort={(reportSort) => update({ reportSort })}
                        showReboots={prefs.showReboots}
                        onReboots={(showReboots) => update({ showReboots })}
                        hideFull={prefs.hideFull}
                        onHideFull={(hideFull) => update({ hideFull })}
                        onReset={() => update(cleared(prefs, 'report'))}
                        onDone={() => setFiltersOpen(false)}
                        doneLabel={`Show ${shown.length} devices`}
                    />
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

/** The Uptime tile, the same on both availability pages. */
export function UptimeTile({ avg, allUp, monitored }: { avg: number | null; allUp: number | null; monitored: number }) {
    return (
        <Tile
            label="Uptime"
            value={fmtUptime(avg)}
            tone={uptimeTone(avg)}
            note={
                <span title="The share of the range when every monitored device was up at once">
                    average of {monitored} device{monitored === 1 ? '' : 's'}
                    {allUp !== null && `; all up ${fmtUptime(allUp)} of the time`}
                </span>
            }
        />
    );
}

function Summary({ data }: { data: MapAvailability }) {
    const s = data.summary;
    const downNow = data.devices.filter((d) => d.down_now).sort(worstFirst);
    return (
        <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
            <UptimeTile avg={s.avg_uptime_pct} allUp={s.all_up_pct} monitored={s.monitored} />
            <Tile
                label="Devices with downtime"
                value={
                    <>
                        {s.with_downtime} <span className="text-sm font-normal text-white/45">of {s.devices}</span>
                    </>
                }
                note={s.devices > s.monitored ? `${s.devices - s.monitored} not monitored` : undefined}
            />
            <Tile label="Outages" value={s.outages} note={outagesNote(s.parent_outages, s.reboots)} />
            <Tile
                label="Down now"
                value={s.down_now}
                tone={s.down_now > 0 ? 'text-rose-300' : 'text-white'}
                note={
                    [
                        downNow.length > 0 ? downNow.slice(0, 2).map((d) => displayName(d)).join(', ') + (downNow.length > 2 ? ` and ${downNow.length - 2} more` : '') : null,
                        (s.paused ?? 0) > 0 ? `${s.paused} paused` : null,
                    ]
                        .filter(Boolean)
                        .join(' · ') || undefined
                }
            />
        </div>
    );
}

export type Hover = { name: string; x: number; y: number } & ({ kind: 'outage'; outage: MapAvailabilityOutage } | { kind: 'reboot'; reboot: MapAvailabilityReboot });

function Table({ data, devices, grouped, boots }: { data: MapAvailability; devices: MapAvailabilityDevice[]; grouped: boolean; boots: boolean }) {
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
                                <DeviceRow key={d.id} data={data} d={d} mapNames={mapNames} from={from} to={to} boots={boots} onHover={onHover(d)} onReboot={onReboot(d)} />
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
    boots = true,
    indent = 0,
}: {
    data: MapAvailability;
    d: MapAvailabilityDevice;
    mapNames: Map<number, string>;
    from: number;
    to: number;
    onHover: (o: MapAvailabilityOutage | null, e: MouseEvent) => void;
    onReboot: (r: MapAvailabilityReboot | null, e: MouseEvent) => void;
    boots?: boolean; // the reboot dots (the pages' Reboots switch)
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
                            <NowMark device={d} />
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
                    aria-label={`${displayName(d)}: ${isMeasured(d) ? `${uptimeText(d)} up` : uptimeText(d).toLowerCase()}${d.reboot_count > 0 ? `, ${d.reboot_count} reboot${d.reboot_count === 1 ? '' : 's'}` : ''}. Open its events`}
                    title={d.paused || !d.monitored ? uptimeText(d) : undefined}
                    className="relative block w-full"
                >
                    <UptimeStrip device={d} from={from} to={to} buckets={data.bucket_count} onHover={onHover} />
                    {boots && d.reboots.length > 0 && <RebootLane device={d} from={from} to={to} onHover={onReboot} />}
                    {!isMeasured(d) && <span className="pointer-events-none absolute inset-0 grid place-items-center text-[10px] text-white/45">{uptimeText(d)}</span>}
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
                        {hover.outage.until_paused ? ' - until paused' : hover.outage.ended_at ? ` - ${fmtStamp(Date.parse(hover.outage.ended_at))}` : ' - still down'}
                    </p>
                    <p className="text-white/55">
                        {fmtDuration(hover.outage.duration_s)}
                        {hover.outage.open && !hover.outage.until_paused ? ' so far' : ''}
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

export function Cards({ data, devices, onOpen, boots = true }: { data: MapAvailability; devices: MapAvailabilityDevice[]; onOpen: (d: MapAvailabilityDevice) => void; boots?: boolean }) {
    const from = Date.parse(data.from);
    const to = Date.parse(data.to);
    const mid = from + (to - from) / 2;
    const day = (t: number) => (inHours(data.range) ? new Date(t).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : new Date(t).toLocaleDateString([], { month: 'short', day: 'numeric' }));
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
                            <NowMark device={d} />
                            <span className="truncate">{displayName(d)}</span>
                        </span>
                        <span className={`text-sm font-semibold tabular-nums ${uptimeTone(d.uptime_pct)}`}>{uptimeText(d)}</span>
                    </span>
                    <span className="relative mb-1.5 mt-2 block">
                        <UptimeStrip device={d} from={from} to={to} buckets={data.bucket_count} height={14} />
                        {boots && d.reboots.length > 0 && <RebootLane device={d} from={from} to={to} />}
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
        isMeasured(device) ? `${device.outage_count} outage${device.outage_count === 1 ? '' : 's'}` : uptimeText(device),
        device.paused && isMeasured(device) ? 'until paused' : null,
        device.reboot_count > 0 ? `${device.reboot_count} reboot${device.reboot_count === 1 ? '' : 's'}` : null,
        device.down_s > 0 ? `${fmtDuration(device.down_s)} down` : null,
    ].filter(Boolean);
    return (
        <Sheet
            onClose={onClose}
            title={
                <span className="flex items-baseline justify-between gap-3">
                    <span className="truncate">{displayName(device)}</span>
                    <span className={`tabular-nums ${uptimeTone(device.uptime_pct)}`}>{isMeasured(device) ? fmtUptime(device.uptime_pct) : ''}</span>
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
                                    {it.outage.until_paused ? ' - until paused' : it.outage.ended_at ? '' : ' - still down'}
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
