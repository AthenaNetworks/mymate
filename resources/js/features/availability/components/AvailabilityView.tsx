import { Fragment, useEffect, useMemo, useRef, useState, type MouseEvent, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { CaretDown, CaretRight, Funnel } from '@phosphor-icons/react';
import { mapAvailabilityPath, navigateTo } from '../../../lib/shellStore';
import { displayName } from '../../../lib/deviceName';
import { useMediaQuery } from '../../../lib/useMediaQuery';
import { describeScope } from '../../../lib/scope';
import { RANGE_WORDS, inHours } from '../../device-page/api/devicePage';
import { setQuery, useLocationHref } from '../../device-page/lib/location';
import { fmtDuration, fmtStamp } from '../../device-page/lib/format';
import { Axis, useScale, useTicks, useWidth } from '../../device-page/components/eventsChart';
import { useMaps } from '../../maps/api/maps';
import { useMapAvailability, type MapAvailabilityDevice, type MapAvailabilityOutage, type MapAvailabilityReboot } from '../../maps/api/mapAvailability';
import { Cards, DeviceRow, DeviceSheet, HoverTip, Sheet, Tile, UptimeTile, type Hover } from '../../maps/components/MapAvailabilityView';
import { RebootDot } from '../../maps/components/UptimeStrip';
import { REBOOT_HINTS, fmtUptime, hideFullDevices, sortDevices, uptimeTone } from '../../maps/lib/availabilityList';
import { scopeParam, useAvailability, type Availability, type AvailabilityCell, type AvailabilityFigures, type AvailabilityMap, type AvailabilityRebootCell } from '../api/availability';
import {
    MAP_SORTS,
    changed,
    cleared,
    deviceSortFor,
    figuresOf,
    mapIsFull,
    prefsQuery,
    readPrefs,
    reportSearch,
    sortLanes,
    urlHasPrefs,
    writePrefs,
    type AvailabilityPagePrefs,
    type MapSort,
    type SubmapView,
} from '../lib/availabilityPrefs';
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
} from './AvailabilityControls';

/**
 * The Availability page (/availability): every map's uptime at a glance. One lane per map, drawn
 * as the share of its devices down at once over the range (red down, amber parent down), with the
 * map's uptime, downtime and outages beside it. Sub-maps are either rolled up into the maps above
 * them (open a map to see its sub-maps, then its own devices) or listed as lanes of their own.
 *
 * A device filter (the alert include / except shape) decides which devices count: device-type
 * chips on the page (all lit; click to drop one, "only" to keep one) and the full editor under
 * More filters. The controls are the map report's, laid out the same way, and the choices the two
 * share (range, filter, Reboots, Hide 100% uptime) carry between them; opening a map's report
 * takes them along. The range, sub-maps view and filter are in the URL and kept per browser; the
 * sort and switches per browser.
 *
 * Reboots are dots along the top of each lane, one per slice in which any of the map's devices
 * rebooted, in the map report's reboot style (an opened map's devices show theirs on their strips).
 */

const SUBMAP_VIEWS: { value: SubmapView; label: string; title: string }[] = [
    { value: 'rolled', label: 'Rolled up', title: 'Each map counts the maps under it; open one to see them' },
    { value: 'separate', label: 'Separate', title: 'Every map on its own, counting only its own devices' },
];

/** The choices kept only per browser (the rest are in the URL). */
const pickLocal = (p: AvailabilityPagePrefs) => ({ sort: p.sort, hideFull: p.hideFull, showReboots: p.showReboots });

/** A lane in the list: a map with the figures it shows, how deep it sits, and its label prefix. */
interface Lane {
    m: AvailabilityMap;
    f: AvailabilityFigures;
    depth: number;
    prefix: string; // "Parent > " in the Separate view, so a sub-map says where it is
}

type LaneTip = { lane: Lane; x: number; y: number } & ({ kind: 'down'; cell: AvailabilityCell } | { kind: 'reboot'; cell: AvailabilityRebootCell });

export function AvailabilityView() {
    const href = useLocationHref();
    const params = new URL(href, window.location.origin).searchParams;
    const fromUrl = readPrefs(params);
    const [local, setLocal] = useState(() => pickLocal(fromUrl));
    const prefs: AvailabilityPagePrefs = { ...fromUrl, ...local };

    const update = (patch: Partial<AvailabilityPagePrefs>) => {
        const next = { ...prefs, ...patch };
        writePrefs(next);
        setLocal(pickLocal(next));
        setQuery(prefsQuery(next));
    };

    // Opened from the menu (no query string): put this browser's choices into the URL, so a copied
    // link opens the same page.
    useEffect(() => {
        const q = prefsQuery(prefs);
        if (!urlHasPrefs(params) && Object.values(q).some((v) => v !== null)) setQuery(q);
        // only on arrival
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        document.title = 'Availability';
    }, []);

    const { data, isLoading, isError, isFetching } = useAvailability(prefs.range, prefs.scope);
    const { data: maps } = useMaps();
    const phone = useMediaQuery('(max-width: 639px)');
    const [open, setOpen] = useState<Set<number>>(new Set());
    const [editing, setEditing] = useState(false);
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [sheet, setSheet] = useState<{ device: MapAvailabilityDevice; mapId: number } | null>(null);

    // Open lanes mean different things in the two views.
    useEffect(() => setOpen(new Set()), [prefs.submaps]);
    const toggle = (id: number) =>
        setOpen((s) => {
            const n = new Set(s);
            if (n.has(id)) n.delete(id);
            else n.add(id);
            return n;
        });

    const tree = useMemo(() => (data ? buildTree(data) : null), [data]);
    const top = useMemo(() => (data && tree ? topLanes(data, tree, prefs.submaps, prefs.sort, prefs.hideFull) : []), [data, tree, prefs.submaps, prefs.sort, prefs.hideFull]);
    const hiddenEmpty = data ? data.maps.filter((m) => figuresOf(m, prefs.submaps).devices === 0 && (prefs.submaps === 'separate' || m.parent_id === null)).length : 0;
    const shownAll = data && tree ? topLanes(data, tree, prefs.submaps, prefs.sort, false) : [];
    const hiddenFull = prefs.hideFull ? shownAll.length - top.length : 0;
    const withDowntime = shownAll.filter((l) => l.f.with_downtime > 0).length;
    const mapsDownNow = shownAll.filter((l) => l.f.down_now > 0).length;

    const filterText = prefs.scope ? describeScope(prefs.scope, maps) : null;

    const counting = data ? `${data.summary.devices} of ${data.visible_devices} devices` : undefined;
    const ranges = <RangePills value={prefs.range} onChange={(range) => update({ range })} />;
    const submapSwitch = <Segments label="Sub-maps" options={SUBMAP_VIEWS} value={prefs.submaps} onChange={(submaps) => update({ submaps })} />;

    return (
        <div className="h-full overflow-y-auto">
            <div className="flex flex-col gap-4 px-4 py-5 sm:px-6">
                <header className="flex flex-wrap items-end justify-between gap-3">
                    <h1 className="text-xl font-semibold tracking-tight text-white">
                        Availability
                        <span className="ml-2 text-sm font-normal text-white/45">every map, last {RANGE_WORDS[prefs.range]}</span>
                    </h1>
                    {phone ? (
                        <button type="button" onClick={() => setFiltersOpen(true)} className={`${ctl} flex min-h-[40px] items-center gap-1.5`}>
                            <Funnel className="h-4 w-4" /> Filters{prefs.scope ? ' · 1' : ''}
                        </button>
                    ) : (
                        <div className="flex items-center gap-2.5">
                            {changed(prefs, 'overview') && <ClearButton onClick={() => update(cleared(prefs, 'overview'))} />}
                            {ranges}
                        </div>
                    )}
                </header>

                {phone ? (
                    <div className="flex flex-col gap-2.5">
                        <div className="flex justify-center">{ranges}</div>
                        {filterText && <PhoneFilterLine filterText={filterText} counting={data ? `${data.summary.devices} of ${data.visible_devices}` : undefined} onClear={() => update({ scope: null })} />}
                    </div>
                ) : (
                    <FilterRow scope={prefs.scope} onScope={(scope) => update({ scope })} onMore={() => setEditing(true)} filterText={filterText} counting={counting}>
                        <span className="flex items-center gap-2 text-xs text-white/50">Sub-maps {submapSwitch}</span>
                        <RebootsToggle on={prefs.showReboots} onChange={(showReboots) => update({ showReboots })} />
                        <HideFullToggle on={prefs.hideFull} onChange={(hideFull) => update({ hideFull })} />
                        <SortSelect options={MAP_SORTS} value={prefs.sort} onChange={(sort) => update({ sort })} />
                        {isFetching && !isLoading && <span className="text-[11px] text-white/35">Updating...</span>}
                    </FilterRow>
                )}

                {isError ? (
                    <p className="py-10 text-center text-sm text-white/55">The availability figures couldn't be loaded.</p>
                ) : isLoading || !data || !tree ? (
                    <p className="py-10 text-center text-sm text-white/45">Loading...</p>
                ) : (
                    <>
                        <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
                            <UptimeTile avg={data.summary.avg_uptime_pct} allUp={data.summary.all_up_pct} monitored={data.summary.monitored} />
                            <Tile
                                label="Maps with downtime"
                                value={
                                    <>
                                        {withDowntime} <span className="text-sm font-normal text-white/45">of {shownAll.length}</span>
                                    </>
                                }
                                note={`${data.summary.with_downtime} device${data.summary.with_downtime === 1 ? '' : 's'} had downtime`}
                            />
                            <Tile label="Outages" value={data.summary.outages} note={outagesNote(data.summary.parent_outages, data.summary.reboots)} />
                            <Tile
                                label="Down now"
                                value={data.summary.down_now}
                                tone={data.summary.down_now > 0 ? 'text-rose-300' : 'text-white'}
                                note={
                                    [data.summary.down_now > 0 ? `on ${mapsDownNow} map${mapsDownNow === 1 ? '' : 's'}` : null, (data.summary.paused ?? 0) > 0 ? `${data.summary.paused} paused` : null]
                                        .filter(Boolean)
                                        .join(' · ') || undefined
                                }
                            />
                        </div>

                        <LegendNotes
                            reboots={prefs.showReboots}
                            keptFrom={data.kept_from}
                            retentionDays={data.retention_days}
                            note="A map's bar height is the share of its devices down at once; maintenance isn't counted. Open a map for its devices' strips."
                        />

                        {top.length === 0 ? (
                            <p className="rounded-2xl bg-white/[0.02] py-10 text-center text-sm text-white/45 ring-1 ring-white/[0.06]">
                                {data.summary.devices === 0 ? 'No devices match this filter.' : 'Every map is at 100%.'}
                            </p>
                        ) : phone ? (
                            <PhoneLanes data={data} tree={tree} lanes={top} prefs={prefs} open={open} onToggle={toggle} onDevice={(device, mapId) => setSheet({ device, mapId })} />
                        ) : (
                            <LaneTable data={data} tree={tree} lanes={top} prefs={prefs} open={open} onToggle={toggle} />
                        )}

                        <p className="text-[11px] text-white/40">
                            Showing {top.length} map{top.length === 1 ? '' : 's'}
                            {prefs.submaps === 'rolled' ? ' (sub-maps rolled up)' : ''}.{hiddenFull > 0 && ` ${hiddenFull} at 100% are hidden.`}
                            {hiddenEmpty > 0 && ` ${hiddenEmpty} with no ${data.filtered ? 'matching ' : ''}devices ${hiddenEmpty === 1 ? "isn't" : "aren't"} listed.`}
                            {data.summary.on_no_map > 0 && ` ${data.summary.on_no_map} device${data.summary.on_no_map === 1 ? ' is' : 's are'} on no map: counted above, in no lane.`}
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
                        sorts={MAP_SORTS}
                        sort={prefs.sort}
                        onSort={(sort) => update({ sort })}
                        showReboots={prefs.showReboots}
                        onReboots={(showReboots) => update({ showReboots })}
                        hideFull={prefs.hideFull}
                        onHideFull={(hideFull) => update({ hideFull })}
                        onReset={() => update(cleared(prefs, 'overview'))}
                        onDone={() => setFiltersOpen(false)}
                        doneLabel={`Show ${data ? data.summary.devices : ''} devices`}
                    />
                </Sheet>
            )}

            {phone && sheet && <PhoneDeviceSheet mapId={sheet.mapId} device={sheet.device} prefs={prefs} onClose={() => setSheet(null)} />}
        </div>
    );
}

// --- The tree of maps and the lanes it gives.

interface Tree {
    byId: Map<number, AvailabilityMap>;
    children: Map<number, AvailabilityMap[]>;
}

function buildTree(data: Availability): Tree {
    const byId = new Map(data.maps.map((m) => [m.id, m]));
    const children = new Map<number, AvailabilityMap[]>();
    for (const m of data.maps) {
        if (m.parent_id !== null) children.set(m.parent_id, [...(children.get(m.parent_id) ?? []), m]);
    }
    return { byId, children };
}

function pathOf(m: AvailabilityMap, tree: Tree): string {
    const names: string[] = [];
    const seen = new Set<number>();
    let cur = m.parent_id !== null ? tree.byId.get(m.parent_id) : undefined;
    while (cur && !seen.has(cur.id)) {
        seen.add(cur.id);
        names.unshift(cur.name);
        cur = cur.parent_id !== null ? tree.byId.get(cur.parent_id) : undefined;
    }
    return names.length ? `${names.join(' › ')} › ` : '';
}

const keep = (f: AvailabilityFigures, hideFull: boolean) => f.devices > 0 && !(hideFull && mapIsFull(f));

/** The lanes the page starts with: top-level maps rolled up, or every map on its own. */
function topLanes(data: Availability, tree: Tree, view: SubmapView, sort: MapSort, hideFull: boolean): Lane[] {
    if (view === 'rolled') {
        const list = data.maps.filter((m) => m.parent_id === null).map((m) => ({ m, f: figuresOf(m, 'rolled'), depth: 0, prefix: '' }));
        return sortLanes(
            list.filter((l) => keep(l.f, hideFull)),
            sort,
        );
    }
    if (sort === 'order') {
        // Map order in the Separate view keeps each sub-map under its parent, indented.
        const out: Lane[] = [];
        const seen = new Set<number>();
        const walk = (list: AvailabilityMap[], depth: number) => {
            for (const m of sortLanes(
                list.map((x) => ({ m: x, f: x.own })),
                'order',
            )) {
                if (seen.has(m.m.id)) continue;
                seen.add(m.m.id);
                if (keep(m.f, hideFull)) out.push({ m: m.m, f: m.f, depth, prefix: '' });
                walk(tree.children.get(m.m.id) ?? [], depth + 1);
            }
        };
        walk(
            data.maps.filter((m) => m.parent_id === null),
            0,
        );
        return out;
    }
    return sortLanes(
        data.maps.map((m) => ({ m, f: m.own, depth: 0, prefix: pathOf(m, tree) })).filter((l) => keep(l.f, hideFull)),
        sort,
    );
}

/** An opened lane's sub-map lanes (Rolled up only), in the page's sort. */
function childLanes(lane: Lane, tree: Tree, sort: MapSort, hideFull: boolean): Lane[] {
    const kids = (tree.children.get(lane.m.id) ?? []).map((m) => ({ m, f: figuresOf(m, 'rolled'), depth: lane.depth + 1, prefix: '' }));
    return sortLanes(
        kids.filter((l) => keep(l.f, hideFull)),
        sort,
    );
}

// --- The lanes, on a wide screen: one table, so an opened map's devices line up with the lanes.

function LaneTable({ data, tree, lanes, prefs, open, onToggle }: { data: Availability; tree: Tree; lanes: Lane[]; prefs: AvailabilityPagePrefs; open: Set<number>; onToggle: (id: number) => void }) {
    const axisRef = useRef<HTMLTableCellElement>(null);
    const width = useWidth(axisRef, [data.range]);
    const scale = useScale(data.from, data.to);
    const ticks = useTicks(data.range, scale.from, scale.to, width);
    const [laneTip, setLaneTip] = useState<LaneTip | null>(null);
    const [hover, setHover] = useState<Hover | null>(null);

    const rows = (lane: Lane): ReactNode => {
        const isOpen = open.has(lane.m.id);
        const kids = isOpen && prefs.submaps === 'rolled' ? childLanes(lane, tree, prefs.sort, prefs.hideFull) : [];
        return (
            <Fragment key={`${lane.m.id}-${lane.depth}`}>
                <LaneRow data={data} lane={lane} boots={prefs.showReboots} isOpen={isOpen} onToggle={() => onToggle(lane.m.id)} onTip={setLaneTip} />
                {kids.length > 0 && (
                    <tr>
                        <th scope="colgroup" colSpan={5} className="border-b border-white/[0.04] py-1 text-left text-[10px] font-medium uppercase tracking-wider text-white/40" style={{ paddingLeft: `${2.25 + lane.depth}rem` }}>
                            Sub-maps
                        </th>
                    </tr>
                )}
                {kids.map(rows)}
                {isOpen && lane.m.own.devices > 0 && <OpenedMap data={data} lane={lane} prefs={prefs} onHover={setHover} />}
            </Fragment>
        );
    };

    return (
        <div className="overflow-x-auto rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
            <table className="w-full min-w-[760px] table-fixed border-separate border-spacing-0 text-xs">
                <thead>
                    <tr className="text-left text-[10px] uppercase tracking-wider text-white/45">
                        <th scope="col" className="w-[18rem] border-b border-white/[0.06] px-4 py-2.5 font-medium">
                            Map
                        </th>
                        <th scope="col" ref={axisRef} className="border-b border-white/[0.06] px-0 py-1.5 font-normal normal-case tracking-normal">
                            <Axis list={ticks} pct={scale.pct} />
                        </th>
                        <th scope="col" className="w-24 border-b border-white/[0.06] px-4 py-2.5 text-right font-medium">
                            Uptime
                        </th>
                        <th scope="col" className="w-24 border-b border-white/[0.06] px-4 py-2.5 text-right font-medium">
                            Down
                        </th>
                        <th scope="col" className="w-24 border-b border-white/[0.06] px-4 py-2.5 text-right font-medium">
                            Outages
                        </th>
                    </tr>
                </thead>
                <tbody>{lanes.map(rows)}</tbody>
            </table>
            {laneTip && <LaneTipCard data={data} tip={laneTip} />}
            {hover && <HoverTip hover={hover} />}
        </div>
    );
}

function LaneRow({ data, lane, boots, isOpen, onToggle, onTip }: { data: Availability; lane: Lane; boots: boolean; isOpen: boolean; onToggle: () => void; onTip: (t: LaneTip | null) => void }) {
    const { m, f } = lane;
    return (
        <tr className="hover:bg-white/[0.02]">
            <th scope="row" className="border-b border-white/[0.04] py-2 pr-3 text-left font-normal" style={{ paddingLeft: `${1 + lane.depth * 1.25}rem` }}>
                <button
                    type="button"
                    onClick={onToggle}
                    aria-expanded={isOpen}
                    title={`${lane.prefix}${m.name}`}
                    className="flex min-w-0 max-w-full items-center gap-1.5 text-left text-[13px] text-white/85 hover:text-white"
                >
                    {isOpen ? <CaretDown className="h-3 w-3 shrink-0 text-white/45" /> : <CaretRight className="h-3 w-3 shrink-0 text-white/45" />}
                    <span className="min-w-0 truncate">
                        {lane.prefix && <span className="text-white/40">{lane.prefix}</span>}
                        <span className={isOpen ? 'font-semibold' : ''}>{m.name}</span>
                    </span>
                    <span className="shrink-0 text-[11px] text-white/40">{f.devices}</span>
                    {f.down_now > 0 && <span title={`${f.down_now} down now`} aria-label={`${f.down_now} down now`} className="h-2 w-2 shrink-0 rounded-full bg-rose-500" />}
                </button>
            </th>
            <td className="border-b border-white/[0.04] px-0 py-1.5">
                <button type="button" onClick={onToggle} tabIndex={-1} aria-hidden className="block w-full">
                    <LaneChart data={data} lane={lane} height={28} boots={boots} onTip={onTip} />
                </button>
            </td>
            <td className={`border-b border-white/[0.04] px-4 py-2 text-right font-medium tabular-nums ${uptimeTone(f.uptime_pct)}`}>{fmtUptime(f.uptime_pct)}</td>
            <td className="border-b border-white/[0.04] px-4 py-2 text-right tabular-nums text-white/65">{f.down_s > 0 ? fmtDuration(f.down_s) : '-'}</td>
            <td className="border-b border-white/[0.04] px-4 py-2 text-right tabular-nums text-white/65">{f.outages > 0 ? f.outages : '-'}</td>
        </tr>
    );
}

/**
 * A lane: per slice, the share of the map's monitored devices that were down (red) and parent down
 * (amber), with a reboot dot along the top of each slice in which any rebooted. The dots take the
 * mouse for their own hover card; the rest of the lane keeps the down one.
 */
function LaneChart({ data, lane, height, boots, onTip }: { data: Availability; lane: Lane; height: number; boots: boolean; onTip?: (t: LaneTip | null) => void }) {
    const n = data.bucket_count;
    const of = Math.max(1, lane.f.monitored);
    const byIndex = useMemo(() => new Map(lane.f.cells.map((c) => [c[0], c])), [lane.f.cells]);
    const onMove = onTip
        ? (e: MouseEvent<SVGSVGElement>) => {
              const box = e.currentTarget.getBoundingClientRect();
              const i = Math.floor(((e.clientX - box.left) / Math.max(1, box.width)) * n);
              const cell = byIndex.get(i);
              onTip(cell ? { kind: 'down', lane, cell, x: e.clientX, y: e.clientY } : null);
          }
        : undefined;
    const dots = boots ? lane.f.reboot_cells : [];
    return (
        <span className="relative block">
            <svg
                viewBox={`0 0 ${n} 1`}
                preserveAspectRatio="none"
                className="block w-full overflow-hidden rounded-[4px] bg-emerald-500/[0.07]"
                style={{ height }}
                aria-hidden
                onMouseMove={onMove}
                onMouseLeave={onTip ? () => onTip(null) : undefined}
            >
                {lane.f.cells.map(([i, down, parent]) => {
                    const total = Math.min(1, (down + parent) / of);
                    const h = Math.max(0.12, total); // a single device of many still shows
                    const downH = (h * down) / Math.max(1, down + parent);
                    return (
                        <Fragment key={i}>
                            {down > 0 && <rect x={i + 0.08} y={1 - downH} width={0.84} height={downH} className="fill-rose-500" />}
                            {parent > 0 && <rect x={i + 0.08} y={1 - h} width={0.84} height={h - downH} className="fill-amber-400" />}
                        </Fragment>
                    );
                })}
            </svg>
            {dots.length > 0 && (
                <span className="pointer-events-none absolute inset-0">
                    {dots.map((c) => (
                        <span
                            key={c[0]}
                            className="pointer-events-auto absolute top-[3px] -ml-1"
                            style={{ left: `${((c[0] + 0.5) / n) * 100}%` }}
                            onMouseEnter={onTip ? (e) => onTip({ kind: 'reboot', lane, cell: c, x: e.clientX, y: e.clientY }) : undefined}
                            onMouseLeave={onTip ? () => onTip(null) : undefined}
                        >
                            <RebootDot estimated={false} />
                        </span>
                    ))}
                </span>
            )}
        </span>
    );
}

function LaneTipCard({ data, tip }: { data: Availability; tip: LaneTip }) {
    const from = Date.parse(data.from);
    const size = (Date.parse(data.to) - from) / data.bucket_count;
    const left = Math.min(tip.x + 14, window.innerWidth - 270);
    const top = Math.min(tip.y + 14, window.innerHeight - 150);
    if (tip.kind === 'reboot') {
        const [i, n, silent, maintenance, ids] = tip.cell;
        const named = ids.map((id) => data.names[id] ?? `#${id}`);
        const outage = n - silent - maintenance;
        // The map report's hint wording; with a mix, how many of each.
        const hints = (
            [
                ['outage', outage],
                ['maintenance', maintenance],
                ['silent', silent],
            ] as const
        ).filter(([, k]) => k > 0);
        return createPortal(
            <div role="tooltip" className="pointer-events-none fixed z-50 w-64 rounded-xl bg-[var(--color-surface-2)] px-3 py-2 text-[11px] leading-relaxed text-white/85 shadow-lg ring-1 ring-white/15" style={{ left, top }}>
                <p className="font-semibold">
                    {tip.lane.prefix}
                    {tip.lane.m.name}
                </p>
                <p className="font-mono text-white/55">
                    {fmtStamp(from + i * size)} - {fmtStamp(from + (i + 1) * size)}
                </p>
                <p className="flex items-center gap-1.5">
                    <RebootDot estimated={false} />
                    {n} reboot{n === 1 ? '' : 's'}
                </p>
                {hints.map(([hint, k]) => (
                    <p key={hint} className={hint === 'silent' ? 'text-amber-200/90' : 'text-white/55'}>
                        {hints.length > 1 ? `${k}: ` : ''}
                        {REBOOT_HINTS[hint]}
                    </p>
                ))}
                <p className="text-white/55">
                    {named.join(', ')}
                    {n > named.length ? ` and ${n - named.length} more` : ''}
                </p>
                <p className="mt-0.5 text-emerald-300/90">Click to open this map</p>
            </div>,
            document.body,
        );
    }
    const [i, down, parent, ids] = tip.cell;
    const of = tip.lane.f.monitored;
    const named = ids.map((id) => data.names[id] ?? `#${id}`);
    const more = down + parent - named.length;
    return createPortal(
        <div role="tooltip" className="pointer-events-none fixed z-50 w-64 rounded-xl bg-[var(--color-surface-2)] px-3 py-2 text-[11px] leading-relaxed text-white/85 shadow-lg ring-1 ring-white/15" style={{ left, top }}>
            <p className="font-semibold">
                {tip.lane.prefix}
                {tip.lane.m.name}
            </p>
            <p className="font-mono text-white/55">
                {fmtStamp(from + i * size)} - {fmtStamp(from + (i + 1) * size)}
            </p>
            <p>
                <span className="text-rose-300">
                    {down + parent} of {of} down ({Math.round((100 * (down + parent)) / Math.max(1, of))}%)
                </span>
                {parent > 0 && <span className="text-amber-200/90"> - {parent} parent down</span>}
            </p>
            <p className="text-white/55">
                {named.join(', ')}
                {more > 0 ? ` and ${more} more` : ''}
            </p>
            <p className="mt-0.5 text-emerald-300/90">Click to open this map</p>
        </div>,
        document.body,
    );
}

/** An opened map's own devices, as the map report's rows, under its lane. */
function OpenedMap({ data, lane, prefs, onHover }: { data: Availability; lane: Lane; prefs: AvailabilityPagePrefs; onHover: (h: Hover | null) => void }) {
    const { data: report, isLoading } = useMapAvailability(lane.m.id, data.range, false, scopeParam(prefs.scope));
    const pad = { paddingLeft: `${2.25 + lane.depth * 1.25}rem` };
    const devices = useMemo(() => (report ? sortDevices(hideFullDevices(report.devices, prefs.hideFull), deviceSortFor(prefs.sort)) : []), [report, prefs.hideFull, prefs.sort]);
    const mapNames = useMemo(() => new Map<number, string>(), []);
    if (isLoading || !report) {
        return (
            <tr>
                <td colSpan={5} className="border-b border-white/[0.04] py-2 text-[11px] text-white/40" style={pad}>
                    Loading its devices...
                </td>
            </tr>
        );
    }
    const from = Date.parse(report.from);
    const to = Date.parse(report.to);
    const hidden = report.devices.length - devices.length;
    const onOutage = (d: MapAvailabilityDevice) => (o: MapAvailabilityOutage | null, e: MouseEvent) => onHover(o ? { kind: 'outage', outage: o, name: displayName(d), x: e.clientX, y: e.clientY } : null);
    const onReboot = (d: MapAvailabilityDevice) => (r: MapAvailabilityReboot | null, e: MouseEvent) => onHover(r ? { kind: 'reboot', reboot: r, name: displayName(d), x: e.clientX, y: e.clientY } : null);
    return (
        <>
            <tr>
                <th scope="colgroup" colSpan={5} className="border-b border-white/[0.04] py-1 pr-4 text-left text-[10px] font-medium uppercase tracking-wider text-white/40" style={pad}>
                    <span className="flex items-center justify-between gap-3">
                        <span>
                            On this map - {report.devices.length} device{report.devices.length === 1 ? '' : 's'}
                            {hidden > 0 && `, ${hidden} at 100% hidden`}
                        </span>
                        <button
                            type="button"
                            onClick={() => navigateTo(mapAvailabilityPath(lane.m.id, lane.m.name) + reportSearch(prefs))}
                            title="This map's report, with the same range and filter"
                            className="normal-case tracking-normal text-emerald-300 hover:underline"
                        >
                            Map report
                        </button>
                    </span>
                </th>
            </tr>
            {devices.map((d) => (
                <DeviceRow key={d.id} data={report} d={d} mapNames={mapNames} from={from} to={to} boots={prefs.showReboots} onHover={onOutage(d)} onReboot={onReboot(d)} indent={1.25 + lane.depth * 1.25} />
            ))}
        </>
    );
}

// --- Phones: a card per lane; opening one shows its sub-maps, then its devices as the map report's cards.

function PhoneLanes({
    data,
    tree,
    lanes,
    prefs,
    open,
    onToggle,
    onDevice,
}: {
    data: Availability;
    tree: Tree;
    lanes: Lane[];
    prefs: AvailabilityPagePrefs;
    open: Set<number>;
    onToggle: (id: number) => void;
    onDevice: (d: MapAvailabilityDevice, mapId: number) => void;
}) {
    const from = Date.parse(data.from);
    const to = Date.parse(data.to);
    const day = (t: number) => (inHours(data.range) ? new Date(t).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : new Date(t).toLocaleDateString([], { month: 'short', day: 'numeric' }));

    const card = (lane: Lane): ReactNode => {
        const isOpen = open.has(lane.m.id);
        const kids = isOpen && prefs.submaps === 'rolled' ? childLanes(lane, tree, prefs.sort, prefs.hideFull) : [];
        const f = lane.f;
        return (
            <Fragment key={`${lane.m.id}-${lane.depth}`}>
                <button
                    type="button"
                    onClick={() => onToggle(lane.m.id)}
                    aria-expanded={isOpen}
                    className="rounded-xl bg-white/[0.02] px-3 py-2.5 text-left ring-1 ring-white/[0.06] active:bg-white/[0.04]"
                    style={{ marginLeft: `${lane.depth * 0.75}rem` }}
                >
                    <span className="flex items-baseline justify-between gap-2">
                        <span className="flex min-w-0 items-center gap-1.5 text-sm text-white/90">
                            {isOpen ? <CaretDown className="h-3 w-3 shrink-0 text-white/45" /> : <CaretRight className="h-3 w-3 shrink-0 text-white/45" />}
                            <span className="truncate">
                                {lane.prefix && <span className="text-white/40">{lane.prefix}</span>}
                                {lane.m.name}
                            </span>
                            <span className="shrink-0 text-[11px] text-white/40">{f.devices}</span>
                            {f.down_now > 0 && <span aria-label={`${f.down_now} down now`} className="h-2 w-2 shrink-0 rounded-full bg-rose-500" />}
                        </span>
                        <span className={`text-sm font-semibold tabular-nums ${uptimeTone(f.uptime_pct)}`}>{fmtUptime(f.uptime_pct)}</span>
                    </span>
                    <span className="mb-1.5 mt-2 block">
                        <LaneChart data={data} lane={lane} height={22} boots={prefs.showReboots} />
                    </span>
                    <span className="block text-[11px] text-white/45">
                        {f.down_s > 0 ? `${fmtDuration(f.down_s)} down` : 'No downtime'}
                        {f.outages > 0 && ` - ${f.outages} outage${f.outages === 1 ? '' : 's'}`}
                    </span>
                </button>
                {kids.map(card)}
                {isOpen && lane.m.own.devices > 0 && <PhoneOpenedMap data={data} lane={lane} prefs={prefs} onDevice={onDevice} />}
            </Fragment>
        );
    };

    return (
        <div className="flex flex-col gap-2">
            <div className="flex justify-between px-1 text-[10px] text-white/45">
                <span>{day(from)}</span>
                <span>{day(from + (to - from) / 2)}</span>
                <span>now</span>
            </div>
            {lanes.map(card)}
        </div>
    );
}

function PhoneOpenedMap({ data, lane, prefs, onDevice }: { data: Availability; lane: Lane; prefs: AvailabilityPagePrefs; onDevice: (d: MapAvailabilityDevice, mapId: number) => void }) {
    const { data: report, isLoading } = useMapAvailability(lane.m.id, data.range, false, scopeParam(prefs.scope));
    const devices = useMemo(() => (report ? sortDevices(hideFullDevices(report.devices, prefs.hideFull), deviceSortFor(prefs.sort)) : []), [report, prefs.hideFull, prefs.sort]);
    return (
        <div className="ml-3 border-l border-white/[0.08] pl-2.5">
            <p className="mb-1.5 text-[10px] uppercase tracking-wider text-white/40">On this map</p>
            {isLoading || !report ? <p className="text-[11px] text-white/40">Loading its devices...</p> : <Cards data={report} devices={devices} boots={prefs.showReboots} onOpen={(d) => onDevice(d, lane.m.id)} />}
        </div>
    );
}

function PhoneDeviceSheet({ mapId, device, prefs, onClose }: { mapId: number; device: MapAvailabilityDevice; prefs: AvailabilityPagePrefs; onClose: () => void }) {
    const { data: report } = useMapAvailability(mapId, prefs.range, false, scopeParam(prefs.scope));
    if (!report) return null;
    return <DeviceSheet data={report} device={report.devices.find((d) => d.id === device.id) ?? device} onClose={onClose} />;
}
