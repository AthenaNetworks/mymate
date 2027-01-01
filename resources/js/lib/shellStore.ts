import { useSyncExternalStore } from 'react';
import { isWall } from './wall';
import { isFleetWide } from './scope';
import type { AlertScope } from '../types';

/**
 * Tiny dependency-free shell store (same pattern as lib/toast.ts) for the NOC
 * console: which workspace view is active, and which device the inspector shows.
 * Lives in the shared core so the shell and the topology feature both read/write
 * it without a cross-feature import. No provider needed.
 */
export type View = 'map' | 'availability' | 'geo' | 'dashboard' | 'devices' | 'device' | 'discovery' | 'graphs' | 'smokeshow' | 'tools' | 'outages' | 'syslog' | 'alerts' | 'upgrades' | 'backups' | 'settings' | 'import' | 'sites' | 'topologies';

/** Per-device inspector view prefs. */
export type ChartMode = 'util' | 'rate';
export type IfaceFilter = 'all' | 'linked' | 'traffic';
/** Which resource a device's map tile shows. Re-exported from types for store use. */
export type TileMetric = 'throughput' | 'cpu' | 'mem' | 'temp';

/** Map link geometry - curved bezier (default) or straight point-to-point. */
export type EdgeStyle = 'curved' | 'straight';

/**
 * How a link attaches to the two cards it joins. 'auto' floats each end to whichever side
 * faces the other card and re-picks as cards move (tidy by default); 'fixed' honours the side
 * an operator pinned the end to by dragging it there.
 */
export type EdgeAttach = 'auto' | 'fixed';

/** OSPF cost badge size on the map - remembered per-browser (GitHub #22 readability). */
export type OspfCostSize = 'sm' | 'md' | 'lg';

/** Map dot grid bounds + defaults. The size is also the snap grid, so the dots mark exactly
 *  where a dragged card can land. Colours are per theme - one grey can't suit both canvases. */
export const MAP_GRID_MIN = 4;
export const MAP_GRID_MAX = 128;
export const MAP_GRID_DEFAULT_SIZE = 16;
export const MAP_GRID_DEFAULT_COLOR = { dark: '#646464', light: '#646464' } as const;

/** Auto-layout algorithm - remembered per-browser; mirrors LayoutKind in lib/layout. */
export type LayoutKind = 'smart' | 'tree-tb' | 'tree-lr' | 'radial' | 'force' | 'dependency';

type ShellState = {
    view: View;
    // Transient off-canvas UI: the mobile nav drawer + inspector sheet.
    // NOT persisted (reset on reload) - unlike the prefs below.
    navOpen: boolean;
    inspectorOpen: boolean;
    selectedDeviceId: number | null;
    activeMapId: number | null;
    // Kept as flat primitive records (not a nested object per id) so each getSnapshot
    // returns a stable scalar - a fresh object per render would loop useSyncExternalStore.
    chartModeById: Record<number, ChartMode>;
    ifaceFilterById: Record<number, IfaceFilter>;
    tileMetricById: Record<number, TileMetric>; // which resource each map tile shows
    edgeStyle: EdgeStyle; // map link geometry - curved (default) or straight
    edgeAttach: EdgeAttach; // links float to the facing side ('auto') or stay on the pinned side ('fixed')
    ospfCostSize: OspfCostSize; // OSPF cost badge size on links
    ospfCostColor: string; // OSPF cost badge colour (hex)
    layoutKind: LayoutKind; // last-chosen auto-layout algorithm
    mapGrid: boolean; // draw the dot grid on the map
    mapGridSize: number; // dot spacing AND snap grid, in flow px
    mapGridColorDark: string; // dot colour on the dark theme (hex)
    mapGridColorLight: string; // dot colour on the light theme (hex)
    mapPortals: 'shown' | 'hidden' | null; // portals toggle; null = never chosen, follow the server default
    wallboard: boolean; // big-screen / TV presentation mode
    mapToolsCollapsed: boolean; // map tools panel folded to a slim rail on the right (lg+ only)
    navCollapsed: boolean; // workspace menu folded into the top bar's hamburger at lg+ too (below lg it always is)
    mapToolsOrphansOnly: boolean; // map tools device list: only devices on no map at all
    deviceInspectorCollapsed: boolean; // device inspector folded to a slim rail on the right (lg+ only)
    // Dashboard: which devices the card grid shows + the auto-page interval.
    // An include / exclude scope, as alert policies use (lib/scope); null = every device, so
    // new devices appear on their own.
    dashboardScope: AlertScope | null;
    dashboardCycleS: number;
};

// --- Page routing: the active view lives in the URL path so a
// reload / shared link / Back-Forward restores the page. No router lib - rides the
// server catch-all (GET /{any} -> app). The map view also carries the open map
// (/maps/{id}-{slug}, see MAP_PAGE); the device page carries its own ids.
const VIEW_TO_PATH: Record<View, string> = {
    map: '/',
    geo: '/geo',
    dashboard: '/dashboard',
    devices: '/devices',
    device: '/devices', // the real path carries the id, see DEVICE_PAGE
    discovery: '/discovery',
    graphs: '/graphs',
    smokeshow: '/smokeshow',
    tools: '/tools',
    outages: '/outages',
    availability: '/availability',
    syslog: '/syslog',
    alerts: '/alerts',
    upgrades: '/upgrades',
    backups: '/backups',
    settings: '/settings',
    import: '/import',
    sites: '/sites', // also /sites/suggested, /sites/unsited and /sites/{id}, see SITES_PAGE
    topologies: '/topologies', // also /topologies/site/{id}, /map/{id} and /device/{id}, see TOPOLOGY_PAGE
};

// The full device page (/devices/{id}, /devices/{id}/ports/{ifId}) carries ids in its path,
// so it's matched by pattern rather than looked up. The page reads the rest of the URL itself.
const DEVICE_PAGE = /^\/devices\/\d+(\/ports\/\d+)?$/;

// A bookmarkable map: /maps/{id} or /maps/{id}-{slug}. Only the id is read - the slug is the
// map's name for people, rewritten to the current name (useMapRoute), so a renamed map's
// old links still open it.
const MAP_PAGE = /^\/maps\/(\d+)(?:-[^/]*)?$/;

// The Sites page's sub-pages: the suggestions, devices without a site, and one site's page.
const SITES_PAGE = /^\/sites\/(suggested|unsited|\d+)$/;
// The Topologies page checking one site, one map, or everything below a device.
const TOPOLOGY_PAGE = /^\/topologies\/(site|map|device)\/\d+$/;
// The older address of a map's availability report, /maps/{id}-{slug}/availability: now the
// Availability page looking at that map (adoptOldReportPath).
const MAP_AVAILABILITY = /^\/maps\/(\d+)(?:-[^/]*)?\/availability$/;

function normalisePath(pathname: string): string {
    return pathname.replace(/\/+$/, '').toLowerCase() || '/';
}

function pathToView(pathname: string): View {
    const p = normalisePath(pathname);
    if (DEVICE_PAGE.test(p)) return 'device';
    if (MAP_PAGE.test(p)) return 'map';
    if (SITES_PAGE.test(p)) return 'sites';
    if (TOPOLOGY_PAGE.test(p)) return 'topologies';
    return (Object.keys(VIEW_TO_PATH) as View[]).find((v) => VIEW_TO_PATH[v] === p) ?? 'map';
}

/** The map id a /maps/{id}-{slug} path names, else null. */
export function mapIdFromPath(pathname: string): number | null {
    const m = normalisePath(pathname).match(MAP_PAGE);
    const id = m ? Number(m[1]) : NaN;
    return Number.isSafeInteger(id) && id > 0 ? id : null;
}

/** What an older map report's address is now, with its query kept: "/availability?view=map:12&range=24h". */
export function reportAddress(pathname: string, search: string): string | null {
    const m = normalisePath(pathname).match(MAP_AVAILABILITY);
    if (!m) return null;
    const rest = search.replace(/^\?/, '');
    return `/availability?view=map:${Number(m[1])}${rest ? `&${rest}` : ''}`;
}

/** Put a map report's older address right before anything reads it. */
function adoptOldReportPath(): void {
    const now = reportAddress(window.location.pathname, window.location.search);
    if (now !== null) window.history.replaceState({}, '', now);
}

/** A map's name as a URL slug: "Core Network (Syd)" -> "core-network-syd". May be empty. */
export function mapSlug(name: string): string {
    return name
        .normalize('NFKD')
        .replace(/[\u0300-\u036f]/g, '') // drop accents: "Café" -> "Cafe"
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 60)
        .replace(/-+$/, '');
}

/** The map view's path for a map: /maps/12-core-network, /maps/12 without a name, / without a map. */
export function mapPath(id: number | null, name?: string): string {
    if (id === null) return '/';
    const slug = name ? mapSlug(name) : '';
    return slug ? `/maps/${id}-${slug}` : `/maps/${id}`;
}

if (typeof window !== 'undefined') adoptOldReportPath();

// Derive the initial view from the URL at module load (before first render -> no flash).
const initialView: View = typeof window !== 'undefined' ? pathToView(window.location.pathname) : 'map';
// A map named in the URL wins over the one remembered in this browser.
const initialMapId: number | null = typeof window !== 'undefined' ? mapIdFromPath(window.location.pathname) : null;

/** A device a /maps/{id}?device={id} link asked to have selected, taken by lib/mapFocus. The query is dropped once read. */
export const initialMapDevice: { mapId: number; deviceId: number } | null = (() => {
    if (initialMapId === null) return null;
    const id = new URLSearchParams(window.location.search).get('device') ?? '';
    return /^\d+$/.test(id) ? { mapId: initialMapId, deviceId: Number(id) } : null;
})();

// The last map a URL asked for (a bookmark, a pasted link, Back/Forward) that hasn't been checked
// against the map list yet. useMapRoute reports it if it's gone or not visible to this user - as
// opposed to a stale id remembered in this browser, which falls back to the default quietly.
let requestedMapId: number | null = initialMapId;

/** Take (and clear) the map id the URL last asked for, if any. */
export function takeRequestedMapId(): number | null {
    const id = requestedMapId;
    requestedMapId = null;
    return id;
}

// --- Persistence: remember the selected device, active map, and
// per-device inspector prefs across reloads (localStorage). The page lives in the URL
//, so it\'s not stored here. Secrets/util never touch storage.
const STORAGE_KEY = 'mymate.shell.v1';
type Persisted = Pick<
    ShellState,
    | 'selectedDeviceId'
    | 'activeMapId'
    | 'chartModeById'
    | 'ifaceFilterById'
    | 'tileMetricById'
    | 'edgeStyle'
    | 'edgeAttach'
    | 'ospfCostSize'
    | 'ospfCostColor'
    | 'layoutKind'
    | 'mapGrid'
    | 'mapGridSize'
    | 'mapGridColorDark'
    | 'mapGridColorLight'
    | 'mapPortals'
    | 'wallboard'
    | 'mapToolsCollapsed'
    | 'navCollapsed'
    | 'mapToolsOrphansOnly'
    | 'deviceInspectorCollapsed'
    | 'dashboardScope'
    | 'dashboardCycleS'
>;

function loadPersisted(): Partial<Persisted> {
    if (typeof window === 'undefined') return {};
    try {
        const raw = window.localStorage.getItem(STORAGE_KEY);
        return raw ? (JSON.parse(raw) as Partial<Persisted>) : {};
    } catch {
        return {};
    }
}
const saved = loadPersisted();

/**
 * The dashboard's saved selection. Before it was a scope it was "All devices" on or off plus a
 * list of ticked ids: a saved pick of devices becomes a scope listing them, so the screen keeps
 * showing the same devices. (Off with nothing ticked showed nothing; it now shows every device.)
 */
function initialDashboardScope(): AlertScope | null {
    if (saved.dashboardScope !== undefined) return saved.dashboardScope;
    const legacy = saved as { dashboardAll?: boolean; dashboardIds?: number[] };
    const ids = Array.isArray(legacy.dashboardIds) ? legacy.dashboardIds.filter((id) => Number.isInteger(id)) : [];
    return legacy.dashboardAll === false && ids.length > 0 ? { type: 'combination', include: { device_ids: ids }, exclude: {} } : null;
}

/** Whole px within bounds; anything unusable (NaN, a hand-edited string) falls back to the default. */
export function clampGridSize(n: unknown): number {
    const v = typeof n === 'number' && Number.isFinite(n) ? Math.round(n) : MAP_GRID_DEFAULT_SIZE;
    return Math.min(MAP_GRID_MAX, Math.max(MAP_GRID_MIN, v));
}

let state: ShellState = {
    view: initialView,
    navOpen: false,
    inspectorOpen: false,
    selectedDeviceId: saved.selectedDeviceId ?? null,
    activeMapId: initialMapId ?? saved.activeMapId ?? null,
    chartModeById: saved.chartModeById ?? {},
    ifaceFilterById: saved.ifaceFilterById ?? {},
    tileMetricById: saved.tileMetricById ?? {},
    edgeStyle: saved.edgeStyle ?? 'curved',
    edgeAttach: saved.edgeAttach ?? 'auto',
    ospfCostSize: saved.ospfCostSize ?? 'md',
    ospfCostColor: saved.ospfCostColor ?? '#a5b4fc', // indigo-300
    layoutKind: saved.layoutKind ?? 'smart',
    mapGrid: saved.mapGrid ?? false,
    mapGridSize: clampGridSize(saved.mapGridSize ?? MAP_GRID_DEFAULT_SIZE),
    mapGridColorDark: saved.mapGridColorDark ?? MAP_GRID_DEFAULT_COLOR.dark,
    mapGridColorLight: saved.mapGridColorLight ?? MAP_GRID_DEFAULT_COLOR.light,
    mapPortals: saved.mapPortals === 'shown' || saved.mapPortals === 'hidden' ? saved.mapPortals : null,
    wallboard: saved.wallboard ?? false,
    mapToolsCollapsed: saved.mapToolsCollapsed ?? false,
    navCollapsed: saved.navCollapsed ?? false,
    mapToolsOrphansOnly: saved.mapToolsOrphansOnly ?? false,
    deviceInspectorCollapsed: saved.deviceInspectorCollapsed ?? false,
    dashboardScope: initialDashboardScope(),
    dashboardCycleS: saved.dashboardCycleS ?? 10,
};
const listeners = new Set<() => void>();

function persist(): void {
    if (typeof window === 'undefined') return;
    try {
        const {
            selectedDeviceId, activeMapId, chartModeById, ifaceFilterById, tileMetricById, edgeStyle, edgeAttach, ospfCostSize, ospfCostColor, layoutKind, wallboard, mapToolsCollapsed, mapToolsOrphansOnly, navCollapsed, deviceInspectorCollapsed,
            mapGrid, mapGridSize, mapGridColorDark, mapGridColorLight, mapPortals, dashboardScope, dashboardCycleS,
        } = state;
        window.localStorage.setItem(
            STORAGE_KEY,
            JSON.stringify({
                selectedDeviceId, activeMapId, chartModeById, ifaceFilterById, tileMetricById, edgeStyle, edgeAttach, ospfCostSize, ospfCostColor, layoutKind, wallboard, mapToolsCollapsed, mapToolsOrphansOnly, navCollapsed, deviceInspectorCollapsed,
                mapGrid, mapGridSize, mapGridColorDark, mapGridColorLight, mapPortals, dashboardScope, dashboardCycleS,
            }),
        );
    } catch {
        /* storage disabled or over quota - ignore */
    }
}

function emit() {
    persist();
    for (const l of listeners) l();
}
function subscribe(cb: () => void) {
    listeners.add(cb);
    return () => {
        listeners.delete(cb);
    };
}

// Push history only when navigating (setView); popstate syncs without re-pushing, so
// there\'s no push/pop loop. Same no-op-if-unchanged guard as the other setters.
function applyView(view: View, opts: { push: boolean }): void {
    if (state.view === view) return;
    // Navigating closes any open mobile overlays.
    state = { ...state, view, navOpen: false, inspectorOpen: false };
    if (opts.push && typeof window !== 'undefined') {
        // The map view goes straight to the open map; useMapRoute then adds its name.
        window.history.pushState({ view }, '', view === 'map' ? mapPath(state.activeMapId) : VIEW_TO_PATH[view]);
    }
    emit();
}

/**
 * Bring the store in line with the URL after Back/Forward or navigateTo(): the view, and the
 * map a /maps/{id} path names. Never pushes history, so there's no push/pop loop.
 */
function syncFromLocation(): void {
    adoptOldReportPath();
    const mapId = mapIdFromPath(window.location.pathname);
    if (mapId !== null) requestedMapId = mapId;
    if (mapId !== null && state.activeMapId !== mapId) {
        state = { ...state, activeMapId: mapId };
        emit();
    }
    applyView(pathToView(window.location.pathname), { push: false });
}

export function setView(view: View): void {
    // Already there, looking at one place: the menu item goes back to everything.
    if (state.view === view && KEEPS_PLACE.has(view) && new URLSearchParams(window.location.search).has('view')) {
        navigateTo(VIEW_TO_PATH[view]);
        return;
    }
    applyView(view, { push: true });
}

/** Fired after navigateTo() changes the URL, so pages that read their own path/query re-render. */
export const NAVIGATE_EVENT = 'mymate:navigate';

/**
 * Go to a full URL (path + query) inside the app, eg the device page. The view follows the
 * path; `replace` swaps the history entry instead of adding one (range/tab tweaks).
 */
export function navigateTo(url: string, opts: { replace?: boolean } = {}): void {
    if (typeof window === 'undefined') return;
    if (opts.replace) window.history.replaceState({}, '', url);
    else window.history.pushState({}, '', url);
    syncFromLocation();
    window.dispatchEvent(new Event(NAVIGATE_EVENT));
}

/**
 * Select a device for the inspector. Picking a DIFFERENT device while the desktop device
 * inspector is collapsed unfolds it - clicking a node is a request to see its card. Pass
 * `reveal: false` for programmatic selection (the inspector's auto-home on load) so a
 * persisted collapse survives a reload.
 */
export function selectDevice(id: number | null, opts: { reveal?: boolean } = {}): void {
    // Picking the device that's already selected still unfolds a collapsed inspector.
    const reveal = (opts.reveal ?? true) && id !== null && state.deviceInspectorCollapsed;
    if (state.selectedDeviceId !== id || reveal) {
        state = {
            ...state,
            selectedDeviceId: id,
            deviceInspectorCollapsed: reveal ? false : state.deviceInspectorCollapsed,
        };
        emit();
    }
}

export function useView(): View {
    return useSyncExternalStore(subscribe, () => state.view);
}

export function useSelectedDeviceId(): number | null {
    return useSyncExternalStore(subscribe, () => state.selectedDeviceId);
}

// Transient off-canvas UI: the mobile nav drawer + inspector sheet.
// Below `lg` the nav rail and inspector are overlays toggled by these flags; at `lg`+
// they\'re always-visible columns and the flags are ignored - except the nav drawer, which
// also serves wide screens once the menu is collapsed (navCollapsed). Not persisted.
export function setNavOpen(open: boolean): void {
    if (state.navOpen === open) return;
    state = { ...state, navOpen: open };
    emit();
}

export function useNavOpen(): boolean {
    return useSyncExternalStore(subscribe, () => state.navOpen);
}

// Workspace menu folded away on a wide screen too, behind the same hamburger and drawer the
// narrow layout uses, to give the page the rail's width. Global + persisted. Changing it closes
// the drawer, so pinning the menu back open doesn't leave the drawer over the page.
export function setNavCollapsed(collapsed: boolean): void {
    if (state.navCollapsed === collapsed && !state.navOpen) return;
    state = { ...state, navCollapsed: collapsed, navOpen: false };
    emit();
}

export function useNavCollapsed(): boolean {
    return useSyncExternalStore(subscribe, () => state.navCollapsed);
}

export function setInspectorOpen(open: boolean): void {
    if (state.inspectorOpen === open) return;
    state = { ...state, inspectorOpen: open };
    emit();
}

export function useInspectorOpen(): boolean {
    return useSyncExternalStore(subscribe, () => state.inspectorOpen);
}

export function setActiveMap(id: number | null): void {
    if (state.activeMapId !== id) {
        state = { ...state, activeMapId: id };
        emit();
    }
}

export function useActiveMapId(): number | null {
    return useSyncExternalStore(subscribe, () => state.activeMapId);
}

// Per-device inspector prefs - each device remembers its own chart
// mode + interface filter; no bleed across devices. Persisted to localStorage.
// getSnapshot returns a primitive (string), so it stays referentially stable.
export function setDeviceChartMode(id: number, mode: ChartMode): void {
    if ((state.chartModeById[id] ?? 'rate') === mode) return;
    state = { ...state, chartModeById: { ...state.chartModeById, [id]: mode } };
    emit();
}

// Default to throughput (rate) - meaningful even without a known speed, unlike util%.
export function useDeviceChartMode(id: number): ChartMode {
    return useSyncExternalStore(subscribe, () => state.chartModeById[id] ?? 'rate');
}

export function setDeviceIfaceFilter(id: number, filter: IfaceFilter): void {
    if ((state.ifaceFilterById[id] ?? 'all') === filter) return;
    state = { ...state, ifaceFilterById: { ...state.ifaceFilterById, [id]: filter } };
    emit();
}

export function useDeviceIfaceFilter(id: number): IfaceFilter {
    return useSyncExternalStore(subscribe, () => state.ifaceFilterById[id] ?? 'all');
}

// Per-device map-tile resource: throughput (default) / cpu / mem / temp. Persisted so a
// tile keeps showing the metric the operator picked across reloads.
export function setDeviceTileMetric(id: number, metric: TileMetric): void {
    if ((state.tileMetricById[id] ?? 'throughput') === metric) return;
    state = { ...state, tileMetricById: { ...state.tileMetricById, [id]: metric } };
    emit();
}

export function useDeviceTileMetric(id: number): TileMetric {
    return useSyncExternalStore(subscribe, () => state.tileMetricById[id] ?? 'throughput');
}

// Map edge geometry: curved (bezier, default) or straight. Global +
// persisted; UtilEdge reads it to pick the path helper. Geometry only - no colour logic.
export function setEdgeStyle(style: EdgeStyle): void {
    if (state.edgeStyle === style) return;
    state = { ...state, edgeStyle: style };
    emit();
}

export function useEdgeStyle(): EdgeStyle {
    return useSyncExternalStore(subscribe, () => state.edgeStyle);
}

// How links attach to cards: 'auto' floats each end to the facing side (re-picks as cards move),
// 'fixed' keeps the side an operator pinned by dragging. Global + persisted; UtilEdge reads it.
export function setEdgeAttach(attach: EdgeAttach): void {
    if (state.edgeAttach === attach) return;
    state = { ...state, edgeAttach: attach };
    emit();
}

export function useEdgeAttach(): EdgeAttach {
    return useSyncExternalStore(subscribe, () => state.edgeAttach);
}

// OSPF cost badge size + colour on map links. Global + persisted; UtilEdge reads them so an
// operator can make the cost legible against their own planning view (GitHub #22).
export function setOspfCostSize(size: OspfCostSize): void {
    if (state.ospfCostSize === size) return;
    state = { ...state, ospfCostSize: size };
    emit();
}

export function useOspfCostSize(): OspfCostSize {
    return useSyncExternalStore(subscribe, () => state.ospfCostSize);
}

export function setOspfCostColor(color: string): void {
    if (state.ospfCostColor === color) return;
    state = { ...state, ospfCostColor: color };
    emit();
}

export function useOspfCostColor(): string {
    return useSyncExternalStore(subscribe, () => state.ospfCostColor);
}

// Auto-layout algorithm: which arrange the map\'s "Tidy" menu last
// applied. Global + persisted; MapCanvas reads it to default the menu selection.
export function setLayoutKind(kind: LayoutKind): void {
    if (state.layoutKind === kind) return;
    state = { ...state, layoutKind: kind };
    emit();
}

export function useLayoutKind(): LayoutKind {
    return useSyncExternalStore(subscribe, () => state.layoutKind);
}

// Map dot grid: on/off from the map toolbar; size + per-theme colour from Settings > Theme.
// Global + persisted per browser, like the link toggles beside it. The size doubles as the
// snap grid, so the dots always mark where a dragged card can land.
export function setMapGrid(on: boolean): void {
    if (state.mapGrid === on) return;
    state = { ...state, mapGrid: on };
    emit();
}

export function useMapGrid(): boolean {
    return useSyncExternalStore(subscribe, () => state.mapGrid);
}

// Inter-map portals: this browser's own show/hide choice from the map toolbar, persisted like the
// dot grid. null until the user first clicks, so the server default (MYMATE_MAP_PORTALS_DEFAULT)
// applies. portalVisibility.ts combines the two; read it through usePortalsShown(), not this.
export function setMapPortals(choice: 'shown' | 'hidden'): void {
    if (state.mapPortals === choice) return;
    state = { ...state, mapPortals: choice };
    emit();
}

export function useMapPortals(): 'shown' | 'hidden' | null {
    return useSyncExternalStore(subscribe, () => state.mapPortals);
}

export function setMapGridSize(size: number): void {
    const v = clampGridSize(size);
    if (state.mapGridSize === v) return;
    state = { ...state, mapGridSize: v };
    emit();
}

export function useMapGridSize(): number {
    return useSyncExternalStore(subscribe, () => state.mapGridSize);
}

export function setMapGridColor(theme: 'dark' | 'light', color: string): void {
    const key = theme === 'light' ? 'mapGridColorLight' : 'mapGridColorDark';
    if (state[key] === color) return;
    state = { ...state, [key]: color };
    emit();
}

export function useMapGridColor(theme: 'dark' | 'light'): string {
    return useSyncExternalStore(subscribe, () => (theme === 'light' ? state.mapGridColorLight : state.mapGridColorDark));
}

// Wallboard / TV mode: chrome-free fullscreen presentation. Global +
// persisted so a TV reload stays in wallboard. The Fullscreen API call lives in the
// toggling component (it needs a user gesture); AppShell syncs this flag with
// `fullscreenchange` so an Esc-exit can\'t leave the UI stuck.
export function setWallboard(on: boolean): void {
    if (state.wallboard === on) return;
    state = { ...state, wallboard: on };
    emit();
}

export function useWallboard(): boolean {
    return useSyncExternalStore(subscribe, () => state.wallboard);
}

// Map tools panel collapsed to a slim rail on the right of the map, freeing the canvas.
// Global + persisted. Desktop (lg+) only; below lg the inspector is a slide-over sheet anyway.
export function setMapToolsCollapsed(collapsed: boolean): void {
    if (state.mapToolsCollapsed === collapsed) return;
    state = { ...state, mapToolsCollapsed: collapsed };
    emit();
}

export function useMapToolsCollapsed(): boolean {
    return useSyncExternalStore(subscribe, () => state.mapToolsCollapsed);
}

// Device inspector collapsed to a slim rail (the selected device's status + name stay
// visible). Separate from mapToolsCollapsed: folding the tools palette shouldn't hide a
// device card you then click, and vice versa. Global + persisted, lg+ only.
export function setDeviceInspectorCollapsed(collapsed: boolean): void {
    if (state.deviceInspectorCollapsed === collapsed) return;
    state = { ...state, deviceInspectorCollapsed: collapsed };
    emit();
}

export function useDeviceInspectorCollapsed(): boolean {
    return useSyncExternalStore(subscribe, () => state.deviceInspectorCollapsed);
}

// Map tools device list filter: only orphaned devices (on no map at all) instead of everything
// not on the current map. Global + persisted.
export function setMapToolsOrphansOnly(on: boolean): void {
    if (state.mapToolsOrphansOnly === on) return;
    state = { ...state, mapToolsOrphansOnly: on };
    emit();
}

export function useMapToolsOrphansOnly(): boolean {
    return useSyncExternalStore(subscribe, () => state.mapToolsOrphansOnly);
}

// Dashboard selection + cadence. Persisted per browser (a shared, server-stored selection is
// planned). The selection is a targeting scope; covering every device is stored as null.
export function setDashboardScope(scope: AlertScope | null): void {
    state = { ...state, dashboardScope: scope && !isFleetWide(scope) ? scope : null };
    emit();
}

export function useDashboardScope(): AlertScope | null {
    return useSyncExternalStore(subscribe, () => state.dashboardScope);
}

export function setDashboardCycleS(seconds: number): void {
    const v = Math.max(2, Math.round(seconds));
    if (state.dashboardCycleS === v) return;
    state = { ...state, dashboardCycleS: v };
    emit();
}

export function useDashboardCycleS(): number {
    return useSyncExternalStore(subscribe, () => state.dashboardCycleS);
}

/** Views that can look at one place (?view=site:12). */
const KEEPS_PLACE: ReadonlySet<View> = new Set<View>(['availability', 'outages']);

/** Views whose page state lives in the query, kept when the start-up URL is tidied. */
const KEEPS_QUERY: ReadonlySet<View> = new Set<View>(['graphs', 'smokeshow', 'availability', 'outages']);

// Keep the store in sync with browser Back/Forward, and normalise the initial URL.
// Registered at module scope (runs once on import) - not a React effect, so StrictMode
// can\'t double-register and there\'s no listener to clean up.
if (typeof window !== 'undefined') {
    window.addEventListener('popstate', syncFromLocation);
    // The device page's own path + query (ids, tab, graph range) is the page, keep it as is.
    // The map view keeps the map it opened on (useMapRoute adds the name once maps load).
    // The Graphs page keeps its query too (?graph=, ?range=, ?end=), so a shared link opens that view,
    // and so do the Availability and Outages pages (?range=, ?state=, ?scope=, ?view=, ...).
    // A public wallboard's /wall/{token} URL is its login, so it's never rewritten.
    if (state.view !== 'device' && !isWall()) {
        const path = state.view === 'map'
            ? mapPath(state.activeMapId)
            : state.view === 'sites'
              ? window.location.pathname // keeps /sites/suggested and /sites/{id}
              : state.view === 'topologies'
                ? window.location.pathname + window.location.search // which site, map or device, and ?view=
                : VIEW_TO_PATH[state.view] + (KEEPS_QUERY.has(state.view) ? window.location.search : '');
        window.history.replaceState({ view: state.view }, '', path);
    }
}
