import { toCombination, type FullScope } from '../../../lib/scope';
import { cleanScope, sharedPrefs, writeShared } from '../../availability/lib/availabilityPrefs';
import type { AlertScope, DeviceType, OutageRange } from '../../../types';
import type { DeviceSort, ListSort, SortDir } from '../api/outageInsights';

/**
 * The Outages page's last-used filters, and its settings (the gear: what Clear resets to and the
 * list's columns) - per-browser conveniences, like the Devices page's.
 * Read defensively: storage can be blocked or hand-edited, and the page must work without it.
 * New fields fall back to their defaults, so prefs saved by an older version still load.
 *
 * The device filter (`scope`, the alert include / except shape) and the Reboots switch are shared
 * with the Availability pages (features/availability/lib/availabilityPrefs), so a filter set on
 * one page applies on the others. Before that the page had its own map and device-type filters;
 * those are turned into the shared filter once, the first time a newer page reads them.
 */
export type OutageStateFilter = 'all' | 'open' | 'closed';
export type OutageColourBy = 'map' | 'type' | 'kind'; // kind: the Lanes view only (the histogram shows map)
export type OutageChartView = 'histogram' | 'lanes';
/** How the list under the chart reads: one row per outage, per device, or per incident. */
export type OutageListView = 'outages' | 'devices' | 'incidents';

export const LIST_VIEWS: { value: OutageListView; label: string; title: string }[] = [
    { value: 'outages', label: 'Outages', title: 'One row per outage' },
    { value: 'devices', label: 'By device', title: 'One row per device: how often and how long it was down' },
    { value: 'incidents', label: 'Incidents', title: 'A device and everything under it that went down with it, as one row' },
];

const LIST_SORTS: ListSort[] = ['started', 'ended', 'duration', 'device', 'ip', 'state', 'cause'];
const DEVICE_SORTS: DeviceSort[] = ['outages', 'downtime', 'longest', 'last', 'uptime', 'name'];

export interface OutagePrefs {
    state: OutageStateFilter;
    scope: FullScope | null; // the device filter, shared with the Availability pages; null = every device
    minDuration: number; // seconds; 0 = show short outages too
    range: OutageRange;
    hideLongDown: boolean; // leave out devices down the whole range for longer than the threshold (settings)
    colourBy: OutageColourBy; // what the histogram's stacked segments (or the lanes) are
    chartView: OutageChartView; // bars of devices going down, or lanes of devices down
    showReboots: boolean; // reboot markers on the charts, shared with the Availability pages
    histogramCollapsed: boolean;
    listView: OutageListView;
    listSort: { sort: ListSort; dir: SortDir }; // the Outages list's column
    deviceSort: { sort: DeviceSort; dir: SortDir }; // By device's column
}

/** The ranges, short to long, named like the Availability pages' where they share one. */
export const OUTAGE_RANGES: { value: OutageRange; label: string; words: string }[] = [
    { value: '1h', label: '1h', words: 'hour' },
    { value: '2h', label: '2h', words: '2 hours' },
    { value: '4h', label: '4h', words: '4 hours' },
    { value: '6h', label: '6h', words: '6 hours' },
    { value: '12h', label: '12h', words: '12 hours' },
    { value: '24h', label: '24h', words: '24 hours' },
    { value: '7d', label: '7d', words: '7 days' },
    { value: '30d', label: '30d', words: '30 days' },
    { value: '90d', label: '90d', words: '90 days' },
    { value: '6mo', label: '6mo', words: '6 months' },
];

/** "last 24 hours", "last hour". */
export function rangeWords(range: OutageRange): string {
    return `last ${OUTAGE_RANGES.find((r) => r.value === range)?.words ?? range}`;
}

/** A range as saved by an older page (1w, 2w, 1mo, 2mo, 3mo), as the nearest one not shorter. */
const OLD_RANGES: Record<string, OutageRange> = { '1w': '7d', '2w': '30d', '1mo': '30d', '2mo': '90d', '3mo': '90d' };

/** A range read from storage or a URL: a known one, an older name for one, or null. */
export function readRange(v: unknown): OutageRange | null {
    if (typeof v !== 'string') return null;
    if (OUTAGE_RANGES.some((r) => r.value === v)) return v as OutageRange;
    return OLD_RANGES[v] ?? null;
}

export const DEVICE_TYPE_OPTIONS: { value: DeviceType; label: string }[] = [
    { value: 'router', label: 'Router' },
    { value: 'switch', label: 'Switch' },
    { value: 'ap', label: 'Access point' },
    { value: 'server', label: 'Server' },
    { value: 'internet', label: 'Internet' },
    { value: 'unknown', label: 'Unknown' },
];

/** "Hide short outages": resolved outages shorter than this many minutes. */
export const MIN_DURATION_OPTIONS = [1, 5, 10, 15, 30];

/** Long-term down: down the whole range and for at least this many hours (the settings' choice). */
export const LONG_DOWN_HOURS_OPTIONS = [2, 6, 12, 24, 72, 168];
export const DEFAULT_LONG_DOWN_HOURS = 24;

/** Flapping: this many outages or more in the view (the settings' choice). */
export const FLAP_COUNT_OPTIONS = [3, 5, 10, 20];
export const DEFAULT_FLAP_COUNT = 5;

const KEY = 'mymate.outages.v1';
export const OUTAGE_DEFAULTS: OutagePrefs = {
    state: 'all',
    scope: null,
    minDuration: 0,
    range: '24h',
    hideLongDown: true,
    colourBy: 'map',
    chartView: 'histogram',
    showReboots: true,
    histogramCollapsed: false,
    listView: 'outages',
    listSort: { sort: 'started', dir: 'desc' },
    deviceSort: { sort: 'outages', dir: 'desc' },
};

const readDir = (v: unknown, fallback: SortDir): SortDir => (v === 'asc' || v === 'desc' ? v : fallback);

function readSort<T extends string>(raw: unknown, known: T[], fallback: { sort: T; dir: SortDir }): { sort: T; dir: SortDir } {
    if (!raw || typeof raw !== 'object') return fallback;
    const r = raw as { sort?: unknown; dir?: unknown };
    return known.includes(r.sort as T) ? { sort: r.sort as T, dir: readDir(r.dir, fallback.dir) } : fallback;
}

export const readListView = (v: unknown): OutageListView | null => (v === 'outages' || v === 'devices' || v === 'incidents' ? v : null);

/** The filter part of the prefs: what Clear resets and the settings panel can set defaults for. */
export type OutageFilters = Pick<OutagePrefs, 'state' | 'scope' | 'minDuration' | 'range' | 'hideLongDown'>;

/** My Mate's own defaults for the filters ("Use My Mate's defaults" in the settings panel). */
export const BUILT_IN_FILTERS: OutageFilters = {
    state: OUTAGE_DEFAULTS.state,
    scope: OUTAGE_DEFAULTS.scope,
    minDuration: OUTAGE_DEFAULTS.minDuration,
    range: OUTAGE_DEFAULTS.range,
    hideLongDown: OUTAGE_DEFAULTS.hideLongDown,
};

/**
 * The device filter an older page's map and device-type choice comes to: devices on that map (and
 * its sub-maps, when they were included) of those types. Null when it was every device.
 */
function legacyScope(raw: Partial<Record<string, unknown>>): FullScope | null {
    const mapId = typeof raw.mapId === 'number' && Number.isInteger(raw.mapId) && raw.mapId > 0 ? raw.mapId : null;
    const types = Array.isArray(raw.deviceTypes) ? DEVICE_TYPE_OPTIONS.map((o) => o.value).filter((t) => (raw.deviceTypes as unknown[]).includes(t)) : [];
    if (mapId === null && (types.length === 0 || types.length === DEVICE_TYPE_OPTIONS.length)) return null;
    const scope: AlertScope = {
        type: 'combination',
        include: { map_ids: mapId !== null ? [mapId] : [], submaps: mapId !== null && raw.submaps !== false, device_types: types.length === DEVICE_TYPE_OPTIONS.length ? [] : types },
        exclude: {},
    };
    return cleanScope(scope);
}

/** Whether a stored object still has an older page's map and device-type filter. */
const hasLegacyFilter = (raw: Partial<Record<string, unknown>>) => 'mapId' in raw || 'deviceTypes' in raw;

/** The filter fields of a stored object, each checked, anything missing or odd taken from `fallback`. */
function readFilters(raw: Partial<Record<string, unknown>>, fallback: OutageFilters): OutageFilters {
    return {
        state: raw.state === 'open' || raw.state === 'closed' || raw.state === 'all' ? raw.state : fallback.state,
        scope: 'scope' in raw ? cleanScope(raw.scope) : hasLegacyFilter(raw) ? legacyScope(raw) : fallback.scope,
        minDuration: raw.minDuration === 0 || MIN_DURATION_OPTIONS.some((m) => m * 60 === raw.minDuration) ? (raw.minDuration as number) : fallback.minDuration,
        range: readRange(raw.range) ?? fallback.range,
        hideLongDown: typeof raw.hideLongDown === 'boolean' ? raw.hideLongDown : fallback.hideLongDown,
    };
}

const scopeKey = (s: FullScope | null) => JSON.stringify(s ? toCombination(s) : null);

/** True when two sets of filters mean the same thing. */
export function sameFilters(a: OutageFilters, b: OutageFilters): boolean {
    return a.state === b.state && scopeKey(a.scope) === scopeKey(b.scope) && a.minDuration === b.minDuration && a.range === b.range && a.hideLongDown === b.hideLongDown;
}

/**
 * The last-used filters and histogram layout. With nothing saved yet the page starts from `defaults`
 * - the user's own Clear defaults when they've set some. The device filter and Reboots come from
 * the store shared with the Availability pages; an older page's map and type filter is moved there
 * once (when that store has no filter of its own yet).
 */
export function loadOutagePrefs(defaults: OutageFilters = BUILT_IN_FILTERS): OutagePrefs {
    const shared = sharedPrefs();
    try {
        const stored = window.localStorage.getItem(KEY);
        const raw = JSON.parse(stored ?? '{}') as Partial<Record<string, unknown>>;
        const filters = readFilters(raw, defaults);
        let scope = shared.scope;
        // An older page's filter, or a first visit's Clear defaults, when no page has set one yet.
        if ((hasLegacyFilter(raw) || stored === null) && scope === null && filters.scope !== null) {
            scope = filters.scope;
            writeShared({ scope });
        }
        return {
            ...filters,
            scope,
            colourBy: raw.colourBy === 'type' || raw.colourBy === 'kind' ? raw.colourBy : 'map',
            chartView: raw.chartView === 'lanes' ? 'lanes' : 'histogram',
            showReboots: shared.showReboots,
            histogramCollapsed: raw.histogramCollapsed === true,
            listView: readListView(raw.listView) ?? OUTAGE_DEFAULTS.listView,
            listSort: readSort(raw.listSort, LIST_SORTS, OUTAGE_DEFAULTS.listSort),
            deviceSort: readSort(raw.deviceSort, DEVICE_SORTS, OUTAGE_DEFAULTS.deviceSort),
        };
    } catch {
        return { ...OUTAGE_DEFAULTS, ...defaults, scope: shared.scope, showReboots: shared.showReboots };
    }
}

/**
 * Keep the page's choices: its own here, Reboots in the shared store. Not the device filter: that's
 * kept (writeShared) when the reader changes it, so a link's filter doesn't replace theirs.
 */
export function saveOutagePrefs(p: Omit<OutagePrefs, 'scope'>): void {
    const { showReboots, ...own } = p;
    writeShared({ showReboots });
    try {
        window.localStorage.setItem(KEY, JSON.stringify(own));
    } catch {
        /* storage disabled or full - the page just starts from the defaults next time */
    }
}

// --- Page settings (the gear): what Clear resets to, and the list's columns ---------------------

/** A column of the outage list. Device can move but is always shown. */
export type OutageColumnId = 'device' | 'ip' | 'started' | 'ended' | 'duration' | 'state' | 'cause' | 'maps';
export type OutageTimeFormat = 'relative' | 'datetime';
/** The State column: the dot and its word, or just the dot (a narrow column; the word on hover). */
export type OutageStateFormat = 'dot-text' | 'dot';
/** Beside the device's name: nothing, its type badge (RTR, SW...) as on the Devices page, or its icon. */
export type OutageDeviceFormat = 'none' | 'label' | 'icon';

export const OUTAGE_COLUMNS: { id: OutageColumnId; label: string; hint?: string; timed?: boolean }[] = [
    { id: 'device', label: 'Device' },
    { id: 'ip', label: 'IP address' },
    { id: 'started', label: 'Started', timed: true },
    { id: 'ended', label: 'Ended', timed: true, hint: 'blank while ongoing' },
    { id: 'duration', label: 'Duration' },
    { id: 'state', label: 'State' },
    { id: 'cause', label: 'Cause' },
    { id: 'maps', label: 'Maps', hint: 'the maps the device is on' },
];

export interface OutageColumn {
    id: OutageColumnId;
    visible: boolean;
}

export interface OutageSettings {
    clearDefaults: OutageFilters; // what Clear resets to (and where a first visit starts)
    columns: OutageColumn[]; // in display order
    startedFormat: OutageTimeFormat;
    endedFormat: OutageTimeFormat;
    stateFormat: OutageStateFormat;
    deviceFormat: OutageDeviceFormat;
    longDownHours: number; // "Hide long-term down": down the whole range and for at least this long
    flapCount: number; // a device with this many outages in the view is flapping
}

/** Today's columns as before; the new ones start hidden, so nothing changes until asked for. */
export const DEFAULT_COLUMNS: OutageColumn[] = [
    { id: 'device', visible: true },
    { id: 'ip', visible: true },
    { id: 'started', visible: true },
    { id: 'ended', visible: false },
    { id: 'duration', visible: true },
    { id: 'state', visible: true },
    { id: 'cause', visible: false },
    { id: 'maps', visible: false },
];

export const DEFAULT_OUTAGE_SETTINGS: OutageSettings = {
    clearDefaults: BUILT_IN_FILTERS,
    columns: DEFAULT_COLUMNS,
    startedFormat: 'relative',
    endedFormat: 'relative',
    stateFormat: 'dot-text',
    deviceFormat: 'icon',
    longDownHours: DEFAULT_LONG_DOWN_HOURS,
    flapCount: DEFAULT_FLAP_COUNT,
};

/**
 * The columns with `id` moved to just before or after `targetId` (dragging a header in the list).
 * Hidden columns stay where they are relative to the rest. Unknown ids leave the list as it is.
 */
export function moveColumn(columns: OutageColumn[], id: OutageColumnId, targetId: OutageColumnId, side: 'before' | 'after'): OutageColumn[] {
    if (id === targetId) return columns;
    const moving = columns.find((c) => c.id === id);
    if (!moving) return columns;
    const rest = columns.filter((c) => c.id !== id);
    const at = rest.findIndex((c) => c.id === targetId);
    if (at < 0) return columns;
    rest.splice(side === 'before' ? at : at + 1, 0, moving);
    return rest;
}

const SETTINGS_KEY = 'mymate.outages.settings.v1';

/**
 * Columns in the saved order, known ones only; a column the saved list lacks (added in a later
 * version) joins at its default position and visibility, and Device is always visible.
 */
function readColumns(raw: unknown): OutageColumn[] {
    const known = new Set<OutageColumnId>(DEFAULT_COLUMNS.map((c) => c.id));
    const out: OutageColumn[] = [];
    if (Array.isArray(raw)) {
        for (const c of raw as Array<Partial<OutageColumn>>) {
            if (c && typeof c.id === 'string' && known.has(c.id as OutageColumnId) && !out.some((o) => o.id === c.id)) {
                out.push({ id: c.id as OutageColumnId, visible: c.id === 'device' ? true : c.visible === true });
            }
        }
    }
    DEFAULT_COLUMNS.forEach((d, i) => {
        if (!out.some((o) => o.id === d.id)) out.splice(Math.min(i, out.length), 0, { ...d });
    });
    return out;
}

const readFormat = (v: unknown): OutageTimeFormat => (v === 'datetime' ? 'datetime' : 'relative');
const readStateFormat = (v: unknown): OutageStateFormat => (v === 'dot' ? 'dot' : 'dot-text');
const readDeviceFormat = (v: unknown): OutageDeviceFormat => (v === 'none' || v === 'label' ? v : 'icon');

export function loadOutageSettings(): OutageSettings {
    try {
        const raw = JSON.parse(window.localStorage.getItem(SETTINGS_KEY) ?? '{}') as Partial<Record<string, unknown>>;
        const defaults = raw.clearDefaults && typeof raw.clearDefaults === 'object' ? (raw.clearDefaults as Partial<Record<string, unknown>>) : {};
        return {
            clearDefaults: readFilters(defaults, BUILT_IN_FILTERS),
            columns: readColumns(raw.columns),
            startedFormat: readFormat(raw.startedFormat),
            endedFormat: readFormat(raw.endedFormat),
            stateFormat: readStateFormat(raw.stateFormat),
            deviceFormat: readDeviceFormat(raw.deviceFormat),
            longDownHours: LONG_DOWN_HOURS_OPTIONS.includes(raw.longDownHours as number) ? (raw.longDownHours as number) : DEFAULT_LONG_DOWN_HOURS,
            flapCount: FLAP_COUNT_OPTIONS.includes(raw.flapCount as number) ? (raw.flapCount as number) : DEFAULT_FLAP_COUNT,
        };
    } catch {
        return DEFAULT_OUTAGE_SETTINGS;
    }
}

export function saveOutageSettings(s: OutageSettings): void {
    try {
        window.localStorage.setItem(SETTINGS_KEY, JSON.stringify(s));
    } catch {
        /* storage disabled or full - the settings last for this visit only */
    }
}
