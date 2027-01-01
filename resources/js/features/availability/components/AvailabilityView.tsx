import { Fragment, useEffect, useMemo, useRef, useState, type MouseEvent, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { CaretDown, CaretRight, Funnel } from '@phosphor-icons/react';
import { navigateTo } from '../../../lib/shellStore';
import { readViewed, viewedHref, viewedKey } from '../../../lib/place';
import { displayName } from '../../../lib/deviceName';
import { useMediaQuery } from '../../../lib/useMediaQuery';
import { describeScope } from '../../../lib/scope';
import { inHours } from '../../device-page/api/devicePage';
import { setQuery, useLocationHref } from '../../device-page/lib/location';
import { fmtDuration, fmtStamp } from '../../device-page/lib/format';
import { Axis, useScale, useTicks, useWidth } from '../../device-page/components/eventsChart';
import { useMaps } from '../../maps/api/maps';
import { usePlaceReport, type MapAvailabilityDevice, type MapAvailabilityOutage, type MapAvailabilityReboot } from '../../maps/api/mapAvailability';
import { Cards, DeviceRow, DeviceSheet, HoverTip, Sheet, Tile, UptimeTile, type Hover } from '../../maps/components/MapAvailabilityView';
import { RebootDot } from '../../maps/components/UptimeStrip';
import { REBOOT_HINTS, fmtUptime, hideFullDevices, sortDevices, uptimeTone } from '../../maps/lib/availabilityList';
import { PlaceHeading, useViewedPlace } from '../../places/components/PlaceHeading';
import { usePlaces } from '../../places/api/places';
import { scopeParam, useAvailability, type Availability, type AvailabilityCell, type AvailabilityFigures, type AvailabilityKind, type AvailabilityList, type AvailabilityMap, type AvailabilityRebootCell, type AvailabilitySite } from '../api/availability';
import { PlaceReport } from './PlaceReport';
import {
    MAP_SORTS,
    SITE_SORTS,
    changed,
    cleared,
    deviceSortFor,
    figuresOf,
    mapIsFull,
    prefsQuery,
    readPrefs,
    sortLanes,
    writePrefs,
    type AvailabilityPagePrefs,
    type MapSort,
    type SiteSort,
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
    Toggle,
    ctl,
    outagesNote,
} from './AvailabilityControls';

/**
 * The Availability page (/availability). Looking at one site, map or device (?view=site:12), it's
 * that place's report (PlaceReport); otherwise it's every map's or site's uptime at a glance, below.
 *
 * One lane per map, drawn
 * as the share of its devices down at once over the range (red down, amber parent down), with the
 * map's uptime, downtime and outages beside it. Sub-maps are either rolled up into the maps above
 * them (open a map to see its sub-maps, then its own devices) or listed as lanes of their own.
 *
 * A device filter (the alert include / except shape) decides which devices count: device-type
 * chips on the page (all lit; click to drop one, "only" to keep one) and the full editor under
 * More filters. The controls are a place's, laid out the same way, and the choices the two share
 * (range, Reboots, Hide 100% uptime) carry between them. The range, list, sub-maps view and filter
 * are in the URL and kept per browser; the sort and switches per browser.
 *
 * The Sites list has a lane per site, worst first, or under its kind by name (Group by kind), to
 * see whether an outage hit only some kinds of site. The devices at no site come last.
 *
 * Reboots are dots along the top of each lane, one per slice in which any of the map's devices
 * rebooted, in the map report's reboot style (an opened map's devices show theirs on their strips).
 */

const SUBMAP_VIEWS: { value: SubmapView; label: string; title: string }[] = [
    { value: 'rolled', label: 'Rolled up', title: 'Each map counts the maps under it; open one to see them' },
    { value: 'separate', label: 'Separate', title: 'Every map on its own, counting only its own devices' },
];

/** The choices kept only per browser (the rest are in the URL). */
const pickLocal = (p: AvailabilityPagePrefs) => ({ sort: p.sort, hideFull: p.hideFull, showReboots: p.showReboots, siteSort: p.siteSort, kindSort: p.kindSort });

const LISTS: { value: AvailabilityList; label: string; title: string }[] = [
    { value: 'maps', label: 'Maps', title: 'A row per map' },
    { value: 'sites', label: 'Sites', title: 'A row per site' },
];

/** A lane in the list: a map or site with the figures it shows, how deep it sits, and its label prefix. */
interface Lane {
    m: Pick<AvailabilityMap, 'id' | 'name' | 'position' | 'own'>; // a site's has position 0
    view: string; // where its devices are: "map:12", "site:12" or "site:none"
    sub?: string; // a site's second line
    f: AvailabilityFigures;
    depth: number;
    prefix: string; // "Parent > " in the Separate view, so a sub-map says where it is
}

type LaneTip = { lane: Lane; x: number; y: number } & ({ kind: 'down'; cell: AvailabilityCell } | { kind: 'reboot'; cell: AvailabilityRebootCell });

export function AvailabilityView() {
    const params = new URL(useLocationHref(), window.location.origin).searchParams;
    const place = readViewed(params);
    // Each place starts afresh: its own filter, and nothing left over from the last one.
    return place ? <PlaceReport key={`${viewedKey(place)}${place.only}`} place={place} params={params} /> : <Overview params={params} />;
}

function Overview({ params }: { params: URLSearchParams }) {
    const fromUrl = readPrefs(params, false);
    const [local, setLocal] = useState(() => pickLocal(fromUrl));
    const { data: places } = usePlaces();
    // Sites aren't open to a restricted operator: theirs is the Maps list, whatever was saved.
    const sitesAllowed = places?.sites !== null;
    const prefs: AvailabilityPagePrefs = { ...fromUrl, ...local, ...(sitesAllowed ? {} : { list: 'maps' as const }) };

    const update = (patch: Partial<AvailabilityPagePrefs>) => {
        const next = { ...prefs, ...patch };
        // A link's filter isn't the reader's own until they change it.
        writePrefs(next, { keepScope: !('scope' in patch) });
        setLocal(pickLocal(next));
        setQuery(prefsQuery(next));
    };

    // Put this browser's choices into the URL, so a copied link opens the same page.
    useEffect(() => {
        setQuery(prefsQuery(prefs));
        // only on arrival
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useViewedPlace('availability', null); // the page's title
    const sites = prefs.list === 'sites';
    const noun = sites ? 'site' : 'map';
    const { data, isLoading, isError, isFetching } = useAvailability(prefs.range, prefs.scope, prefs.list);
    const { data: maps } = useMaps();
    const phone = useMediaQuery('(max-width: 639px)');
    const [open, setOpen] = useState<Set<string>>(new Set());
    const [editing, setEditing] = useState(false);
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [sheet, setSheet] = useState<{ device: MapAvailabilityDevice; view: string } | null>(null);

    // Open lanes mean different things in the two sub-map views.
    useEffect(() => setOpen(new Set()), [prefs.submaps]);
    const toggle = (id: string) =>
        setOpen((s) => {
            const n = new Set(s);
            if (n.has(id)) n.delete(id);
            else n.add(id);
            return n;
        });

    const tree = useMemo(() => (data ? buildTree(data) : null), [data]);
    const lanes = (hideFull: boolean) => {
        if (!data || !tree) return [];
        return sites ? siteLanes(data.sites ?? [], prefs.groupKinds ? prefs.kindSort : prefs.siteSort, hideFull) : topLanes(data, tree, prefs.submaps, prefs.sort, hideFull);
    };
    const shownAll = lanes(false);
    const top = prefs.hideFull ? lanes(true) : shownAll;
    const hiddenEmpty = !data
        ? 0
        : sites
          ? (data.sites ?? []).filter((s) => s.figures.devices === 0).length
          : (data.maps ?? []).filter((m) => figuresOf(m, prefs.submaps).devices === 0 && (prefs.submaps === 'separate' || m.parent_id === null)).length;
    const hiddenFull = shownAll.length - top.length;
    const withDowntime = shownAll.filter((l) => l.f.with_downtime > 0).length;
    const downNowOn = shownAll.filter((l) => l.f.down_now > 0).length;
    // The devices at no site: last, in neither the count of sites nor any kind.
    const siteless: Lane | null = sites && data?.no_site && keep(data.no_site, prefs.hideFull) ? sitelessLane(data.no_site) : null;
    const groups: LaneGroup[] = [
        ...(sites && prefs.groupKinds ? kindGroups(data?.kinds ?? [], data?.sites ?? [], shownAll, top) : [{ key: 'all', heading: null, lanes: top }]),
        ...(siteless ? [{ key: 'none', heading: null, lanes: [siteless] }] : []),
    ].filter((g) => g.heading !== null || g.lanes.length > 0);

    const filterText = prefs.scope ? describeScope(prefs.scope, maps) : null;

    const counting = data ? `${data.summary.devices} of ${data.visible_devices} devices` : undefined;
    const ranges = <RangePills value={prefs.range} onChange={(range) => update({ range })} />;
    const listSwitch = <Segments label="List" options={LISTS} value={prefs.list} onChange={(list) => update({ list })} />;
    const kindToggle = <Toggle on={prefs.groupKinds} onChange={(groupKinds) => update({ groupKinds })} label="Group by kind" title="Put each site under its kind, by name" />;
    const submapSwitch = <Segments label="Sub-maps" options={SUBMAP_VIEWS} value={prefs.submaps} onChange={(submaps) => update({ submaps })} />;

    return (
        <div className="h-full overflow-y-auto">
            <div className="flex flex-col gap-4 px-4 py-5 sm:px-6">
                <PlaceHeading page="availability" place={null} info={undefined} range={prefs.range}>
                    {phone ? (
                        <button type="button" onClick={() => setFiltersOpen(true)} className={`${ctl} flex min-h-[44px] items-center gap-1.5`}>
                            <Funnel className="h-4 w-4" /> Filters{prefs.scope ? ' · 1' : ''}
                        </button>
                    ) : (
                        <>
                            {changed(prefs, 'overview') && <ClearButton onClick={() => update(cleared(prefs, 'overview'))} />}
                            {ranges}
                        </>
                    )}
                </PlaceHeading>

                {phone ? (
                    <div className="flex flex-col gap-2.5">
                        <div className="flex justify-center">{ranges}</div>
                        {sitesAllowed && <div className="flex justify-center">{listSwitch}</div>}
                        {filterText && <PhoneFilterLine filterText={filterText} counting={data ? `${data.summary.devices} of ${data.visible_devices}` : undefined} onClear={() => update({ scope: null })} />}
                    </div>
                ) : (
                    <FilterRow scope={prefs.scope} onScope={(scope) => update({ scope })} onMore={() => setEditing(true)} filterText={filterText} counting={counting}>
                        {sitesAllowed && <span className="flex items-center gap-2 text-xs text-white/50">List {listSwitch}</span>}
                        {sites ? kindToggle : <span className="flex items-center gap-2 text-xs text-white/50">Sub-maps {submapSwitch}</span>}
                        <RebootsToggle on={prefs.showReboots} onChange={(showReboots) => update({ showReboots })} />
                        <HideFullToggle on={prefs.hideFull} onChange={(hideFull) => update({ hideFull })} />
                        {sites ? (
                            <SortSelect options={SITE_SORTS} value={prefs.groupKinds ? prefs.kindSort : prefs.siteSort} onChange={(s) => update(prefs.groupKinds ? { kindSort: s } : { siteSort: s })} />
                        ) : (
                            <SortSelect options={MAP_SORTS} value={prefs.sort} onChange={(sort) => update({ sort })} />
                        )}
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
                                label={sites ? 'Sites with downtime' : 'Maps with downtime'}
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
                                    [data.summary.down_now > 0 && downNowOn > 0 ? `${sites ? 'at' : 'on'} ${downNowOn} ${noun}${downNowOn === 1 ? '' : 's'}` : null, (data.summary.paused ?? 0) > 0 ? `${data.summary.paused} paused` : null]
                                        .filter(Boolean)
                                        .join(' · ') || undefined
                                }
                            />
                        </div>

                        <LegendNotes
                            reboots={prefs.showReboots}
                            keptFrom={data.kept_from}
                            retentionDays={data.retention_days}
                            note={`A ${noun}'s bar height is the share of its devices down at once; maintenance isn't counted. Open a ${noun} for its devices' strips.`}
                        />

                        {groups.length === 0 ? (
                            <p className="rounded-2xl bg-white/[0.02] py-10 text-center text-sm text-white/45 ring-1 ring-white/[0.06]">
                                {data.summary.devices === 0 ? 'No devices match this filter.' : `Every ${noun} is at 100%.`}
                            </p>
                        ) : phone ? (
                            <PhoneLanes data={data} tree={tree} groups={groups} prefs={prefs} open={open} onToggle={toggle} onDevice={(device, view) => setSheet({ device, view })} />
                        ) : (
                            <LaneTable data={data} tree={tree} groups={groups} prefs={prefs} open={open} onToggle={toggle} />
                        )}

                        <p className="text-[11px] text-white/40">
                            Showing {top.length} {noun}
                            {top.length === 1 ? '' : 's'}
                            {siteless && `, and the ${siteless.f.devices} device${siteless.f.devices === 1 ? '' : 's'} with no site`}
                            {!sites && prefs.submaps === 'rolled' ? ' (sub-maps rolled up)' : ''}.{hiddenFull > 0 && ` ${hiddenFull} at 100% are hidden.`}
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
                        submaps={sites ? kindToggle : submapSwitch}
                        submapsLabel={sites ? 'Sites' : 'Sub-maps'}
                        {...(sites
                            ? { sorts: SITE_SORTS as { value: MapSort; label: string }[], sort: prefs.groupKinds ? prefs.kindSort : prefs.siteSort, onSort: (s: MapSort) => update(prefs.groupKinds ? { kindSort: s as SiteSort } : { siteSort: s as SiteSort }) }
                            : { sorts: MAP_SORTS, sort: prefs.sort, onSort: (sort: MapSort) => update({ sort }) })}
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

            {phone && sheet && <PhoneDeviceSheet view={sheet.view} device={sheet.device} prefs={prefs} onClose={() => setSheet(null)} />}
        </div>
    );
}

// --- The tree of maps and the lanes it gives.

interface Tree {
    byId: Map<number, AvailabilityMap>;
    children: Map<number, AvailabilityMap[]>;
}

function buildTree(data: Availability): Tree {
    const maps = data.maps ?? [];
    const byId = new Map(maps.map((m) => [m.id, m]));
    const children = new Map<number, AvailabilityMap[]>();
    for (const m of maps) {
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
    const maps = data.maps ?? [];
    if (view === 'rolled') {
        const list = maps.filter((m) => m.parent_id === null).map((m) => ({ m, view: `map:${m.id}`, f: figuresOf(m, 'rolled'), depth: 0, prefix: '' }));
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
                if (keep(m.f, hideFull)) out.push({ m: m.m, view: `map:${m.m.id}`, f: m.f, depth, prefix: '' });
                walk(tree.children.get(m.m.id) ?? [], depth + 1);
            }
        };
        walk(
            maps.filter((m) => m.parent_id === null),
            0,
        );
        return out;
    }
    return sortLanes(
        maps.map((m) => ({ m, view: `map:${m.id}`, f: m.own, depth: 0, prefix: pathOf(m, tree) })).filter((l) => keep(l.f, hideFull)),
        sort,
    );
}

/** An opened lane's sub-map lanes (Rolled up only), in the page's sort. */
function childLanes(lane: Lane, tree: Tree, sort: MapSort, hideFull: boolean): Lane[] {
    const kids = (tree.children.get(lane.m.id) ?? []).map((m) => ({ m, view: `map:${m.id}`, f: figuresOf(m, 'rolled'), depth: lane.depth + 1, prefix: '' }));
    return sortLanes(
        kids.filter((l) => keep(l.f, hideFull)),
        sort,
    );
}

// --- Sites.

/** Lanes under a heading (a kind of site), or without one. */
interface LaneGroup {
    key: string;
    heading: KindHeading | null;
    lanes: Lane[];
}

interface KindHeading {
    label: string;
    about: string; // "3 sites · 2 had downtime · 1 device down now"
    f: AvailabilityKind['figures'];
}

const devicesText = (n: number) => `${n} device${n === 1 ? '' : 's'}`;

function siteLanes(sites: AvailabilitySite[], sort: SiteSort, hideFull: boolean): Lane[] {
    return sortLanes(
        sites
            .filter((s) => keep(s.figures, hideFull))
            .map((s) => ({ m: { id: s.id, name: s.name, position: 0, own: s.figures }, view: `site:${s.id}`, sub: `${s.kind_label} · ${devicesText(s.figures.devices)}`, f: s.figures, depth: 0, prefix: '' })),
        sort,
    );
}

const sitelessLane = (f: AvailabilityFigures): Lane => ({ m: { id: 0, name: 'No site', position: 0, own: f }, view: 'site:none', sub: devicesText(f.devices), f, depth: 0, prefix: '' });

/** A group per kind, by name. A kind whose sites are all hidden keeps its heading, which says so. */
function kindGroups(kinds: AvailabilityKind[], sites: AvailabilitySite[], all: Lane[], shown: Lane[]): LaneGroup[] {
    const kindOf = new Map(sites.map((s) => [s.id, s.kind]));
    return kinds.map((k) => {
        const mine = all.filter((l) => kindOf.get(l.m.id) === k.key);
        const hit = mine.filter((l) => l.f.with_downtime > 0).length;
        const downtime = hit === 0 ? 'no downtime' : mine.length === 1 ? 'had downtime' : hit === mine.length ? `all ${hit} had downtime` : `${hit} had downtime`;
        const about = [`${mine.length} site${mine.length === 1 ? '' : 's'}`, downtime, k.figures.down_now > 0 ? `${devicesText(k.figures.down_now)} down now` : null].filter(Boolean).join(' · ');
        return { key: k.key, heading: { label: k.label, about, f: k.figures }, lanes: shown.filter((l) => kindOf.get(l.m.id) === k.key) };
    });
}

/** Look at a lane's site or map on its own. */
function viewLane(lane: Lane) {
    navigateTo(viewedHref('/availability', { kind: lane.sub !== undefined ? 'site' : 'map', id: lane.m.id, only: false }));
}

// --- The lanes, on a wide screen: one table, so an opened map's devices line up with the lanes.

function LaneTable({ data, tree, groups, prefs, open, onToggle }: { data: Availability; tree: Tree; groups: LaneGroup[]; prefs: AvailabilityPagePrefs; open: Set<string>; onToggle: (id: string) => void }) {
    const axisRef = useRef<HTMLTableCellElement>(null);
    const width = useWidth(axisRef, [data.range]);
    const scale = useScale(data.from, data.to);
    const ticks = useTicks(data.range, scale.from, scale.to, width);
    const [laneTip, setLaneTip] = useState<LaneTip | null>(null);
    const [hover, setHover] = useState<Hover | null>(null);

    const rows = (lane: Lane): ReactNode => {
        const isOpen = open.has(lane.view);
        const kids = isOpen && prefs.list === 'maps' && prefs.submaps === 'rolled' ? childLanes(lane, tree, prefs.sort, prefs.hideFull) : [];
        return (
            <Fragment key={`${lane.view}-${lane.depth}`}>
                <LaneRow data={data} lane={lane} boots={prefs.showReboots} isOpen={isOpen} onToggle={() => onToggle(lane.view)} onTip={setLaneTip} />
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
                            {prefs.list === 'sites' ? 'Site' : 'Map'}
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
                <tbody>
                    {groups.map((g) => (
                        <Fragment key={g.key}>
                            {g.heading && <KindRow heading={g.heading} />}
                            {/* After the kinds, the devices at no site stand apart from the last of them. */}
                            {g.key === 'none' && groups.some((o) => o.heading) && (
                                <tr aria-hidden>
                                    <td colSpan={5} className="h-3 border-b border-white/[0.06] bg-white/[0.03]" />
                                </tr>
                            )}
                            {g.lanes.map(rows)}
                        </Fragment>
                    ))}
                </tbody>
            </table>
            {laneTip && <LaneTipCard data={data} tip={laneTip} />}
            {hover && <HoverTip hover={hover} />}
        </div>
    );
}

/** A kind of site's heading, with its figures. */
function KindRow({ heading }: { heading: KindHeading }) {
    const { f } = heading;
    const cell = 'border-b border-white/[0.06] bg-white/[0.03] px-4 py-2.5';
    return (
        <tr>
            <th scope="colgroup" colSpan={2} className={`${cell} text-left text-[13px] font-semibold text-white/90`}>
                {heading.label} <span className="ml-1.5 text-xs font-normal text-white/55">{heading.about}</span>
            </th>
            <td className={`${cell} text-right font-semibold tabular-nums ${uptimeTone(f.uptime_pct)}`}>{fmtUptime(f.uptime_pct)}</td>
            <td className={`${cell} text-right font-medium tabular-nums text-white/75`}>{f.down_s > 0 ? fmtDuration(f.down_s) : '-'}</td>
            <td className={`${cell} text-right font-medium tabular-nums text-white/75`}>{f.outages > 0 ? f.outages : '-'}</td>
        </tr>
    );
}

function LaneRow({ data, lane, boots, isOpen, onToggle, onTip }: { data: Availability; lane: Lane; boots: boolean; isOpen: boolean; onToggle: () => void; onTip: (t: LaneTip | null) => void }) {
    const { m, f } = lane;
    const downDot = f.down_now > 0 && <span role="img" title={`${f.down_now} down now`} aria-label={`${f.down_now} down now`} className="inline-block h-2 w-2 shrink-0 rounded-full bg-rose-500" />;
    return (
        <tr className="hover:bg-white/[0.02]">
            <th scope="row" className="border-b border-white/[0.04] py-2 pr-3 text-left font-normal" style={{ paddingLeft: `${1 + lane.depth * 1.25}rem` }}>
                <span className="flex items-center justify-between gap-2">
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
                            {lane.sub && downDot && <span className="mr-1.5">{downDot}</span>}
                            <span className={isOpen ? 'font-semibold' : ''}>{m.name}</span>
                            {lane.sub && <span className="block truncate text-[11px] text-white/50">{lane.sub}</span>}
                        </span>
                        {!lane.sub && <span className="shrink-0 text-[11px] text-white/40">{f.devices}</span>}
                        {!lane.sub && downDot}
                    </button>
                    {lane.sub && lane.m.id > 0 && (
                        <button type="button" onClick={() => viewLane(lane)} aria-label={`View ${m.name}`} className="shrink-0 rounded px-1 text-[11px] text-emerald-300 hover:underline">
                            View site
                        </button>
                    )}
                </span>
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
                <p className="mt-0.5 text-emerald-300/90">Click to open {tip.lane.sub === undefined ? 'this map' : tip.lane.m.id > 0 ? 'this site' : 'these devices'}</p>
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
            <p className="mt-0.5 text-emerald-300/90">Click to open {tip.lane.sub === undefined ? 'this map' : tip.lane.m.id > 0 ? 'this site' : 'these devices'}</p>
        </div>,
        document.body,
    );
}

/** An opened map's own devices, as the map report's rows, under its lane. */
function OpenedMap({ data, lane, prefs, onHover }: { data: Availability; lane: Lane; prefs: AvailabilityPagePrefs; onHover: (h: Hover | null) => void }) {
    const { data: report, isLoading } = usePlaceReport(lane.view, data.range, { submaps: false, scope: scopeParam(prefs.scope) });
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
                            {lane.sub === undefined ? 'On this map' : lane.m.id > 0 ? 'At this site' : 'At no site'} - {report.devices.length} device{report.devices.length === 1 ? '' : 's'}
                            {hidden > 0 && `, ${hidden} at 100% hidden`}
                        </span>
                        {lane.sub === undefined && (
                            <button type="button" onClick={() => viewLane(lane)} title="Only this map, with its sub-maps" className="normal-case tracking-normal text-emerald-300 hover:underline">
                                View map
                            </button>
                        )}
                    </span>
                </th>
            </tr>
            {devices.map((d) => (
                <DeviceRow key={d.id} data={report} d={d} mapNames={mapNames} from={from} to={to} boots={prefs.showReboots} onHover={onOutage(d)} onReboot={onReboot(d)} indent={1.25 + lane.depth * 1.25} />
            ))}
        </>
    );
}

// --- Phones: a card per lane; opening one shows its sub-maps, then its devices as a report's cards.

function PhoneLanes({
    data,
    tree,
    groups,
    prefs,
    open,
    onToggle,
    onDevice,
}: {
    data: Availability;
    tree: Tree;
    groups: LaneGroup[];
    prefs: AvailabilityPagePrefs;
    open: Set<string>;
    onToggle: (id: string) => void;
    onDevice: (d: MapAvailabilityDevice, view: string) => void;
}) {
    const from = Date.parse(data.from);
    const to = Date.parse(data.to);
    const day = (t: number) => (inHours(data.range) ? new Date(t).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : new Date(t).toLocaleDateString([], { month: 'short', day: 'numeric' }));

    const card = (lane: Lane): ReactNode => {
        const isOpen = open.has(lane.view);
        const kids = isOpen && prefs.list === 'maps' && prefs.submaps === 'rolled' ? childLanes(lane, tree, prefs.sort, prefs.hideFull) : [];
        const f = lane.f;
        return (
            <Fragment key={`${lane.view}-${lane.depth}`}>
                <button
                    type="button"
                    onClick={() => onToggle(lane.view)}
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
                        {lane.sub && ` - ${lane.sub.split(' · ')[0]}`}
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
            {groups.map((g) => (
                <Fragment key={g.key}>
                    {g.heading && (
                        <div className="flex items-baseline justify-between gap-2 px-1 pt-2">
                            <span className="min-w-0 text-sm font-semibold text-white/90">
                                {g.heading.label} <span className="ml-1 text-[11px] font-normal text-white/50">{g.heading.about}</span>
                            </span>
                            <span className={`text-sm font-semibold tabular-nums ${uptimeTone(g.heading.f.uptime_pct)}`}>{fmtUptime(g.heading.f.uptime_pct)}</span>
                        </div>
                    )}
                    {g.lanes.map(card)}
                </Fragment>
            ))}
        </div>
    );
}

function PhoneOpenedMap({ data, lane, prefs, onDevice }: { data: Availability; lane: Lane; prefs: AvailabilityPagePrefs; onDevice: (d: MapAvailabilityDevice, view: string) => void }) {
    const { data: report, isLoading } = usePlaceReport(lane.view, data.range, { submaps: false, scope: scopeParam(prefs.scope) });
    const devices = useMemo(() => (report ? sortDevices(hideFullDevices(report.devices, prefs.hideFull), deviceSortFor(prefs.sort)) : []), [report, prefs.hideFull, prefs.sort]);
    return (
        <div className="ml-3 border-l border-white/[0.08] pl-2.5">
            <p className="mb-1.5 flex items-center justify-between text-[10px] uppercase tracking-wider text-white/40">
                {lane.sub === undefined ? 'On this map' : lane.m.id > 0 ? 'At this site' : 'At no site'}
                {lane.m.id > 0 && (
                    <button type="button" onClick={() => viewLane(lane)} className="min-h-11 px-2 text-xs normal-case tracking-normal text-emerald-300">
                        {lane.sub === undefined ? 'View map' : 'View site'}
                    </button>
                )}
            </p>
            {isLoading || !report ? <p className="text-[11px] text-white/40">Loading its devices...</p> : <Cards data={report} devices={devices} boots={prefs.showReboots} onOpen={(d) => onDevice(d, lane.view)} />}
        </div>
    );
}

function PhoneDeviceSheet({ view, device, prefs, onClose }: { view: string; device: MapAvailabilityDevice; prefs: AvailabilityPagePrefs; onClose: () => void }) {
    const { data: report } = usePlaceReport(view, prefs.range, { submaps: false, scope: scopeParam(prefs.scope) });
    if (!report) return null;
    return <DeviceSheet data={report} device={report.devices.find((d) => d.id === device.id) ?? device} onClose={onClose} />;
}
