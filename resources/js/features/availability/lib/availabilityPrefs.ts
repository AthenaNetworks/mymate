import { EVENT_RANGES, type EventRange } from '../../device-page/api/devicePage';
import { SCOPE_DEVICE_TYPES, isFleetWide, toCombination, type FullScope } from '../../../lib/scope';
import type { AlertScope, DeviceType } from '../../../types';
import type { AvailabilityFigures, AvailabilityMap } from '../api/availability';

// The Availability page's choices. The range, the sub-maps view and the device filter are in the
// URL too, so a copied link opens the same page; everything is also kept per browser, so the page
// opens the way it was left.

export type MapSort = 'worst' | 'outages' | 'name' | 'order';
export type SubmapView = 'rolled' | 'separate';

export const MAP_SORTS: { value: MapSort; label: string }[] = [
    { value: 'worst', label: 'Worst first' },
    { value: 'outages', label: 'Most outages' },
    { value: 'name', label: 'Name' },
    { value: 'order', label: 'Map order' },
];

export interface AvailabilityPagePrefs {
    range: EventRange;
    sort: MapSort;
    submaps: SubmapView;
    hideFull: boolean; // hide maps (and an opened map's devices) at 100% with nothing recorded
    showReboots: boolean; // the reboot dots on the lanes
    scope: FullScope | null; // null = every device
}

const KEY = 'mymate.availability.v1';
export const DEFAULT_PREFS: AvailabilityPagePrefs = { range: '7d', sort: 'worst', submaps: 'rolled', hideFull: false, showReboots: true, scope: null };

const isRange = (v: unknown): v is EventRange => typeof v === 'string' && (EVENT_RANGES as readonly string[]).includes(v);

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

function fromStorage(): AvailabilityPagePrefs {
    try {
        const raw = JSON.parse(window.localStorage.getItem(KEY) ?? '{}') as Partial<Record<string, unknown>>;
        return {
            range: isRange(raw.range) ? raw.range : DEFAULT_PREFS.range,
            sort: MAP_SORTS.some((s) => s.value === raw.sort) ? (raw.sort as MapSort) : DEFAULT_PREFS.sort,
            submaps: raw.submaps === 'separate' ? 'separate' : 'rolled',
            hideFull: raw.hideFull === true,
            showReboots: raw.showReboots !== false,
            scope: cleanScope(raw.scope),
        };
    } catch {
        return DEFAULT_PREFS;
    }
}

/** The page's choices: the URL's where it has them, else this browser's. */
export function readPrefs(params: URLSearchParams): AvailabilityPagePrefs {
    const stored = fromStorage();
    const range = params.get('range');
    const submaps = params.get('submaps');
    let scope = stored.scope;
    if (params.has('scope')) {
        try {
            scope = cleanScope(JSON.parse(params.get('scope') ?? ''));
        } catch {
            scope = null;
        }
    }
    return {
        ...stored,
        range: isRange(range) ? range : stored.range,
        submaps: submaps === 'separate' || submaps === 'rolled' ? submaps : stored.submaps,
        scope,
    };
}

export function writePrefs(p: AvailabilityPagePrefs): void {
    try {
        window.localStorage.setItem(KEY, JSON.stringify(p));
    } catch {
        // private mode or full storage: the choice just doesn't stick
    }
}

/** The query string for these choices (defaults left out). */
export function prefsQuery(p: AvailabilityPagePrefs): Record<string, string | null> {
    return {
        range: p.range === DEFAULT_PREFS.range ? null : p.range,
        submaps: p.submaps === 'rolled' ? null : p.submaps,
        scope: p.scope ? JSON.stringify(p.scope) : null,
    };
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

/** Down now first, then lowest uptime, then most downtime, then name; maps with nothing monitored last. */
function worst(a: { f: AvailabilityFigures; m: AvailabilityMap }, b: { f: AvailabilityFigures; m: AvailabilityMap }): number {
    const ua = a.f.uptime_pct ?? 101;
    const ub = b.f.uptime_pct ?? 101;
    return Number(b.f.down_now > 0) - Number(a.f.down_now > 0) || ua - ub || b.f.down_s - a.f.down_s || collator.compare(a.m.name, b.m.name);
}

/**
 * Order a list of sibling lanes. Map order is the sidebar's (position, then name); the others
 * compare the lanes' figures.
 */
export function sortLanes<T extends { f: AvailabilityFigures; m: AvailabilityMap }>(list: T[], sort: MapSort): T[] {
    const out = [...list];
    switch (sort) {
        case 'outages':
            return out.sort((a, b) => b.f.outages - a.f.outages || worst(a, b));
        case 'name':
            return out.sort((a, b) => collator.compare(a.m.name, b.m.name) || a.m.id - b.m.id);
        case 'order':
            return out.sort((a, b) => a.m.position - b.m.position || collator.compare(a.m.name, b.m.name));
        default:
            return out.sort(worst);
    }
}
