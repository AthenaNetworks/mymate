import { EVENT_RANGES, type EventRange } from '../../device-page/api/devicePage';
import { SCOPE_DEVICE_TYPES, isFleetWide, toCombination, type FullScope } from '../../../lib/scope';
import type { AlertScope, DeviceType } from '../../../types';
import type { AvailabilityFigures, AvailabilityList, AvailabilityMap } from '../api/availability';
import { SORTS, type AvailabilitySort } from '../../maps/lib/availabilityList';

// The choices of the Availability page (/availability), which shows the whole network or one place
// (?view=site:12). The two share one set: the range, Reboots and "Hide 100% uptime" carry from one
// to the other, and each adds its own sort and sub-maps view. What's in the URL too (the range,
// list, sub-maps view and filter) wins over what this browser remembers, so a copied link opens
// the same page; everything is kept per browser.
//
// The device filter is kept only from the whole network: at a place it starts off and isn't saved.
// A filter that came in a link isn't saved either, until the reader changes it.

export type MapSort = 'worst' | 'outages' | 'reboots' | 'name' | 'order';
export type SubmapView = 'rolled' | 'separate';
export type SiteSort = Exclude<MapSort, 'order'>;
/** The map report's sub-maps: left out, counted in one list, or listed under each sub-map. */
export type ReportSubmaps = 'off' | 'included' | 'grouped';

export const MAP_SORTS: { value: MapSort; label: string }[] = [
    { value: 'worst', label: 'Worst first' },
    { value: 'outages', label: 'Most outages' },
    { value: 'reboots', label: 'Most reboots' },
    { value: 'name', label: 'Name' },
    { value: 'order', label: 'Map order' },
];

export const SITE_SORTS = MAP_SORTS.filter((s): s is { value: SiteSort; label: string } => s.value !== 'order');

export const REPORT_SUBMAPS: { value: ReportSubmaps; label: string; title: string }[] = [
    { value: 'off', label: 'Off', title: "Only the devices on this map" },
    { value: 'included', label: 'Included', title: 'The devices on this map and every map under it, in one list' },
    { value: 'grouped', label: 'Grouped', title: 'The devices on this map and every map under it, under each sub-map' },
];

export interface AvailabilityPagePrefs {
    // shared by both pages
    range: EventRange;
    hideFull: boolean; // hide maps / devices at 100% with nothing recorded
    showReboots: boolean; // the reboot dots
    scope: FullScope | null; // null = every device
    // the Availability page
    sort: MapSort;
    submaps: SubmapView;
    list: AvailabilityList;
    siteSort: SiteSort; // the Sites list
    groupKinds: boolean; // sites under their kind...
    kindSort: SiteSort; // ...and how each kind's are sorted
    // one place
    reportSort: AvailabilitySort;
    reportSubmaps: ReportSubmaps;
}

const KEY = 'mymate.availability.v1';
/** The map report's own key before the pages shared one: read once for its sort. */
const OLD_REPORT_KEY = 'mymate.mapAvailability';

export const DEFAULT_PREFS: AvailabilityPagePrefs = {
    range: '7d',
    hideFull: false,
    showReboots: true,
    scope: null,
    sort: 'worst',
    submaps: 'rolled',
    list: 'maps',
    siteSort: 'worst',
    groupKinds: false,
    kindSort: 'name',
    reportSort: 'worst',
    reportSubmaps: 'included',
};

const isRange = (v: unknown): v is EventRange => typeof v === 'string' && (EVENT_RANGES as readonly string[]).includes(v);
const isReportSubmaps = (v: unknown): v is ReportSubmaps => v === 'off' || v === 'included' || v === 'grouped';
const readSiteSort = (v: unknown, fallback: SiteSort): SiteSort => SITE_SORTS.find((s) => s.value === v)?.value ?? fallback;
const isReportSort = (v: unknown): v is AvailabilitySort => SORTS.some((s) => s.value === v);

/** A scope worth keeping: the combination shape, or null when it covers every device. */
export function cleanScope(raw: unknown): FullScope | null {
    if (!raw || typeof raw !== 'object') return null;
    try {
        const full = toCombination(raw as AlertScope);
        return isFleetWide(full) ? null : full;
    } catch {
        return null;
    }
}

function read(key: string): Partial<Record<string, unknown>> {
    try {
        const raw: unknown = JSON.parse(window.localStorage.getItem(key) ?? '{}');
        return raw && typeof raw === 'object' ? (raw as Partial<Record<string, unknown>>) : {};
    } catch {
        return {};
    }
}

function fromStorage(): AvailabilityPagePrefs {
    const raw = read(KEY);
    // The map report used to keep its own sort, with "By sub-map" as one of them.
    const old = raw.reportSort === undefined ? read(OLD_REPORT_KEY) : {};
    return {
        range: isRange(raw.range) ? raw.range : DEFAULT_PREFS.range,
        hideFull: raw.hideFull === true,
        showReboots: raw.showReboots !== false,
        scope: cleanScope(raw.scope),
        sort: MAP_SORTS.some((s) => s.value === raw.sort) ? (raw.sort as MapSort) : DEFAULT_PREFS.sort,
        submaps: raw.submaps === 'separate' ? 'separate' : 'rolled',
        list: raw.list === 'sites' ? 'sites' : 'maps',
        siteSort: readSiteSort(raw.siteSort, DEFAULT_PREFS.siteSort),
        groupKinds: raw.groupKinds === true,
        kindSort: readSiteSort(raw.kindSort, DEFAULT_PREFS.kindSort),
        reportSort: isReportSort(raw.reportSort) ? raw.reportSort : isReportSort(old.sort) ? old.sort : DEFAULT_PREFS.reportSort,
        reportSubmaps: isReportSubmaps(raw.reportSubmaps) ? raw.reportSubmaps : old.sort === 'submap' ? 'grouped' : DEFAULT_PREFS.reportSubmaps,
    };
}

/** The scope a URL names, or undefined when it names none. */
function urlScope(params: URLSearchParams): FullScope | null | undefined {
    if (!params.has('scope')) return undefined;
    try {
        return cleanScope(JSON.parse(params.get('scope') ?? ''));
    } catch {
        return null;
    }
}

/** The choices: the URL's where it has them, else this browser's (at a place, without its filter). */
export function readPrefs(params: URLSearchParams, atPlace: boolean): AvailabilityPagePrefs {
    const stored = fromStorage();
    const list = params.get('list');
    const range = params.get('range');
    const submaps = params.get('submaps');
    const scope = urlScope(params);
    return {
        ...stored,
        range: isRange(range) ? range : stored.range,
        scope: scope === undefined ? (atPlace ? null : stored.scope) : scope,
        list: list === 'sites' || list === 'maps' ? list : stored.list,
        groupKinds: params.get('group') === 'kind' || (list !== 'sites' && stored.groupKinds),
        submaps: submaps === 'separate' || submaps === 'rolled' ? submaps : stored.submaps,
        // the report's links from before it had three ways: submaps=1 / 0
        reportSubmaps: isReportSubmaps(submaps) ? submaps : submaps === '1' ? 'included' : submaps === '0' ? 'off' : stored.reportSubmaps,
    };
}

/** Keep these choices. `keepScope` leaves the saved device filter as it is. */
export function writePrefs(p: AvailabilityPagePrefs, { keepScope = false }: { keepScope?: boolean } = {}): void {
    try {
        window.localStorage.setItem(KEY, JSON.stringify(keepScope ? { ...p, scope: fromStorage().scope } : p));
    } catch {
        // private mode or full storage: the choice just doesn't stick
    }
}

/** This browser's choices, URL aside: for the Outages page, which shares the device filter and Reboots. */
export function sharedPrefs(): AvailabilityPagePrefs {
    return fromStorage();
}

/** Change some of this browser's choices, keeping the rest (the Outages page's device filter and Reboots). */
export function writeShared(patch: Partial<Pick<AvailabilityPagePrefs, 'scope' | 'showReboots'>>): void {
    writePrefs({ ...fromStorage(), ...patch });
}

/** The Availability page's query string for these choices (defaults left out). */
export function prefsQuery(p: AvailabilityPagePrefs): Record<string, string | null> {
    return {
        range: p.range === DEFAULT_PREFS.range ? null : p.range,
        list: p.list === DEFAULT_PREFS.list ? null : p.list,
        group: p.list === 'sites' && p.groupKinds ? 'kind' : null,
        submaps: p.list === 'sites' || p.submaps === DEFAULT_PREFS.submaps ? null : p.submaps,
        scope: p.scope ? JSON.stringify(p.scope) : null,
    };
}

/** A place's query string for these choices (defaults left out). */
export function reportQuery(p: AvailabilityPagePrefs, isMap: boolean): Record<string, string | null> {
    return {
        range: p.range === DEFAULT_PREFS.range ? null : p.range,
        submaps: !isMap || p.reportSubmaps === DEFAULT_PREFS.reportSubmaps ? null : p.reportSubmaps,
        scope: p.scope ? JSON.stringify(p.scope) : null,
    };
}

const SHARED = ['range', 'hideFull', 'showReboots', 'scope'] as const;
const same = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b);

/** What's being viewed: everything, a map (which has sub-maps), or a site or device. */
export type Viewing = 'overview' | 'map' | 'place';

/** Whether anything the page's Clear button resets differs from the defaults. Maps or Sites is what's being viewed, so it stays. */
export function changed(p: AvailabilityPagePrefs, page: Viewing): boolean {
    const own = page === 'overview' ? (['sort', 'submaps', 'siteSort', 'groupKinds', 'kindSort'] as const) : page === 'map' ? (['reportSort', 'reportSubmaps'] as const) : (['reportSort'] as const);
    return [...SHARED, ...own].some((k) => !same(p[k], DEFAULT_PREFS[k]));
}

/** These choices with what a page's Clear button resets put back (the other page's own kept). */
export function cleared(p: AvailabilityPagePrefs, page: Viewing): AvailabilityPagePrefs {
    const base = { ...p, range: DEFAULT_PREFS.range, hideFull: DEFAULT_PREFS.hideFull, showReboots: DEFAULT_PREFS.showReboots, scope: null };
    return page === 'overview' ? { ...base, sort: DEFAULT_PREFS.sort, submaps: DEFAULT_PREFS.submaps, siteSort: DEFAULT_PREFS.siteSort, groupKinds: DEFAULT_PREFS.groupKinds, kindSort: DEFAULT_PREFS.kindSort } : { ...base, reportSort: DEFAULT_PREFS.reportSort, ...(page === 'map' ? { reportSubmaps: DEFAULT_PREFS.reportSubmaps } : {}) };
}

/** The device sort that matches a map sort, for an opened map's devices. */
export function deviceSortFor(sort: MapSort): AvailabilitySort {
    return sort === 'order' ? 'worst' : sort;
}

// --- The device-type chips: every type lit by default; click one to drop it, "only" keeps just one.

const ALL_TYPES = SCOPE_DEVICE_TYPES.map((t) => t.value);

/** Whether a type counts under this filter's type rules (maps and devices aside). */
export function typeLit(scope: FullScope | null, t: DeviceType): boolean {
    if (!scope) return true;
    const inc = scope.include.device_types;
    return (inc.length === 0 || inc.includes(t)) && !scope.exclude.device_types.includes(t);
}

const base = (scope: FullScope | null): FullScope => scope ?? toCombination(null);

/** Light or drop one type, keeping the rest of the filter. */
export function toggleType(scope: FullScope | null, t: DeviceType): FullScope | null {
    const s = base(scope);
    const lit = typeLit(scope, t);
    let include = s.include.device_types;
    let exclude = s.exclude.device_types;
    if (lit) {
        exclude = [...exclude, t];
    } else {
        exclude = exclude.filter((x) => x !== t);
        if (include.length > 0 && !include.includes(t)) include = [...include, t];
    }
    // Every type included is the same as none: keep the chips' state in the exclusions.
    if (ALL_TYPES.every((x) => include.includes(x))) include = [];
    return cleanScope({ ...s, include: { ...s.include, device_types: include }, exclude: { ...s.exclude, device_types: exclude } });
}

/** Keep only this type. */
export function onlyType(scope: FullScope | null, t: DeviceType): FullScope | null {
    const s = base(scope);
    return cleanScope({
        ...s,
        include: { ...s.include, device_types: [] },
        exclude: { ...s.exclude, device_types: ALL_TYPES.filter((x) => x !== t) },
    });
}

/** How many maps, devices and exceptions the filter sets beyond the type chips (the More filters badge). */
export function moreCount(scope: FullScope | null): number {
    if (!scope) return 0;
    const { include: i, exclude: e } = scope;
    return i.map_ids.length + i.device_ids.length + e.map_ids.length + e.device_ids.length;
}

// --- Lanes: which figures a map shows, and in what order.

/** The figures a map's lane shows: rolled up with its sub-maps, or its own devices only. */
export function figuresOf(m: AvailabilityMap, view: SubmapView): AvailabilityFigures {
    return view === 'rolled' && m.rolled ? m.rolled : m.own;
}

/** At 100% with nothing recorded: what "Hide maps at 100%" leaves out. */
export function mapIsFull(f: AvailabilityFigures): boolean {
    return f.monitored > 0 && f.with_downtime === 0 && f.outages === 0 && f.down_now === 0;
}

const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

type Named = Pick<AvailabilityMap, 'id' | 'name' | 'position'>;

/** Down now first, then lowest uptime, then most downtime, then name; maps with nothing monitored last. */
function worst(a: { f: AvailabilityFigures; m: Named }, b: { f: AvailabilityFigures; m: Named }): number {
    const ua = a.f.uptime_pct ?? 101;
    const ub = b.f.uptime_pct ?? 101;
    return Number(b.f.down_now > 0) - Number(a.f.down_now > 0) || ua - ub || b.f.down_s - a.f.down_s || collator.compare(a.m.name, b.m.name);
}

/**
 * Order a list of sibling lanes. Map order is the sidebar's (position, then name); the others
 * compare the lanes' figures.
 */
export function sortLanes<T extends { f: AvailabilityFigures; m: Named }>(list: T[], sort: MapSort): T[] {
    const out = [...list];
    switch (sort) {
        case 'outages':
            return out.sort((a, b) => b.f.outages - a.f.outages || worst(a, b));
        case 'reboots':
            return out.sort((a, b) => b.f.reboots - a.f.reboots || worst(a, b));
        case 'name':
            return out.sort((a, b) => collator.compare(a.m.name, b.m.name) || a.m.id - b.m.id);
        case 'order':
            return out.sort((a, b) => a.m.position - b.m.position || collator.compare(a.m.name, b.m.name));
        default:
            return out.sort(worst);
    }
}
