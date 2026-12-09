import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
// Marker clustering: an access network puts thousands of devices on a few thousand sites, all
// stacked on the same points. Drawing every marker at once locks the browser; the cluster group
// collapses them into count-bubbles that split apart as you zoom, so the whole fleet renders
// smoothly. The default cluster icons are CSS-drawn divs (no image requests), so it stays
// CSP-clean like the rest of the map.
import 'leaflet.markercluster';
import 'leaflet.markercluster/dist/MarkerCluster.css';
import 'leaflet.markercluster/dist/MarkerCluster.Default.css';
import { CaretDoubleRight, ListBullets, MagnifyingGlass, MapPin, X } from '@phosphor-icons/react';
import { useDebounced, useDeviceList } from '../../devices/api/getDevices';
import { useUpdateDevice } from '../../devices/api/updateDevice';
import { useIsAdmin } from '../../auth/api/auth';
import { useMapConfig, useGeocode } from '../api/geo';
import { useBackhauls, useGeoDevices, type GeoDevice } from '../api/sites';
import { useMapChannel } from '../../topology/hooks/useMapChannel';
import { displayName } from '../../../lib/deviceName';
import { GeoClusterMenu, type GeoClusterTarget } from './GeoClusterMenu';
import { GeoDeviceMenu, type GeoMenuTarget } from './GeoDeviceMenu';
import { GeoFilterBar, GeoFilterButton, filterActive, passesFilter } from './GeoFilter';
import { GeoZoomControls } from './GeoZoomControls';
import { ShortcutHelp } from '../../topology/components/ShortcutHelp';
import { isUncovered } from '../../topology/lib/keyboard';
import { keyHint, useMapKeys } from '../../topology/lib/shortcuts';
import { useEscapeToClose } from '../../../lib/useEscapeToClose';
import { GoToLocation } from './GoToLocation';
import { MapTilesControl } from './MapTilesControl';
import { useMapTiles } from '../../../lib/mapTiles';
import { textLabel } from '../lib/textLabel';
import { LayerToggle, NO_FILTER, loadGeoFilter, loadLayerPrefs, loadPlacePanelCollapsed, persistGeoFilter, persistLayerPrefs, persistPlacePanelCollapsed, type GeoFilter, type LayerPrefs } from './geoLayers';
import { pushToast } from '../../../lib/toast';
import { StatusDot } from '../../../components/StatusDot';
import type { Device, DeviceStatus } from '../../../types';

/** A device being placed (or its pin moved): all the panel needs to show and save it. */
type PlacingDevice = Pick<Device, 'id' | 'name'>;

const STATUS_COLOR: Record<DeviceStatus, string> = { up: '#34d399', down: '#f43f5e', unknown: '#52525b' };

/** A pulse's length when the server doesn't say (MYMATE_GEOMAP_ALERT_PULSE_MS): three 0.7s rings. */
const PULSE_DEFAULT_MS = 2100;
/** A ring's natural pace: a pulse is as many rings of about this long as fit its length. */
const PULSE_RING_MS = 700;
/** How close together two changes at one pin or cluster share a pulse, and how many can show at
 *  once (a site losing power). */
const PULSE_MERGE_MS = 500;
/** How long a device picked from search stays ringed. */
const FOUND_MS = 3500;
const PULSE_MAX = 40;

// Pins come from the compact geo feed (GitHub #22), not the full device list: id, name, status
// and the effective coordinates the backend resolves (own pin, else site, else uplink). A device
// sitting at a placed site is therefore "placed" without an own pin, so it shows on the map and
// is left out of the unplaced list. Dragging it still writes its own latitude/longitude.
const UNPLACED_PAGE = 200;

// How long a finger has to rest on a pin to open its menu, and how far it may drift meanwhile.
const LONG_PRESS_MS = 500;
const LONG_PRESS_SLOP = 10;
/** A long press this close to a pin (px) counts as on it, for fingers that land just beside the dot. */
const PIN_REACH = 22;

/**
 * Room to leave around a cluster's devices when clicking it zooms in, so the outer sub-clusters
 * land clear of the window edge and the controls (zoom pill top-left, Filter top-right, layer
 * toggles bottom-left) instead of half off-screen. A little less on a small screen so the zoom
 * still goes in, but never under three quarters of it.
 */
function clusterZoomPadding(map: L.Map): { paddingTopLeft: L.Point; paddingBottomRight: L.Point } {
    const size = map.getSize();
    const scale = Math.max(0.75, Math.min(1, Math.min(size.x, size.y) / 600));
    return {
        paddingTopLeft: L.point(Math.round(120 * scale), Math.round(120 * scale)),
        paddingBottomRight: L.point(Math.round(110 * scale), Math.round(110 * scale)),
    };
}

/**
 * The leaflet.markercluster internals the click zoom and search read (stable through 1.5.x, the
 * version package.json pins, and untyped): a cluster's zoom level, its device count and the
 * clusters it splits into.
 */
type ClusterInternals = { _zoom: number; _childCount: number; _childClusters: unknown[] };

/** A cluster's internals, or null if the library no longer has them as expected (callers fall back). */
function internals(c: unknown): ClusterInternals | null {
    const x = c as Partial<ClusterInternals> | null | undefined;
    return x && typeof x._zoom === 'number' && typeof x._childCount === 'number' && Array.isArray(x._childClusters) ? (x as ClusterInternals) : null;
}

/** The clusters `c` splits into, those that read as expected. */
const childClusters = (c: ClusterInternals): ClusterInternals[] => c._childClusters.map(internals).filter((x): x is ClusterInternals => x !== null);

/** The closest the map zooms by itself when the server doesn't say (MYMATE_GEOMAP_AUTO_ZOOM_MAX). */
const AUTO_ZOOM_MAX = 16;

/**
 * Clicking a cluster: the library's own zoom (MarkerCluster.zoomToBounds) fits the devices with no
 * padding, so the outermost ones sit on the window edge, and it jumps there. This follows the same
 * steps but with padding, flying there like Fit to view. A cluster that stays one bubble down to
 * max zoom (a site's co-located devices) is left alone: the library spiderfies it.
 *
 * It never zooms past `cap` (MYMATE_GEOMAP_AUTO_ZOOM_MAX), so a small group doesn't land at
 * building level with no context: clicked at or past the cap the cluster fans out where it is,
 * and if it's still one bubble when the zoom reaches the cap, it fans out there.
 */
function zoomIntoCluster(map: L.Map, group: L.MarkerClusterGroup, cluster: L.MarkerCluster, maxZoom: number, cap: number): void {
    const mapZoom = map.getZoom();
    const pad = clusterZoomPadding(map);
    const bounds = cluster.getBounds();
    const c = internals(cluster);
    if (!c) {
        // The library changed under us: fit the devices with room, up to the cap, and leave it there.
        if (mapZoom >= cap) cluster.spiderfy();
        else map.flyToBounds(bounds, { ...pad, duration: 0.6, maxZoom: cap });
        return;
    }
    let bottom = c;
    for (let only = childClusters(bottom); bottom._childClusters.length === 1 && only.length === 1; only = childClusters(bottom)) bottom = only[0];
    if (bottom._zoom === maxZoom && bottom._childCount === c._childCount) return;

    if (mapZoom >= cap) {
        cluster.spiderfy();
        return;
    }

    const fitZoom = map.getBoundsZoom(bounds, false, pad.paddingTopLeft.add(pad.paddingBottomRight));

    // The zoom at which every device in it is its own pin; past that there's nothing more to split.
    let zoom = c._zoom + 1;
    let children = childClusters(c);
    while (children.length > 0 && fitZoom > zoom) {
        zoom++;
        children = children.flatMap(childClusters);
    }

    // Every move centres on the devices themselves (inside the padding), not on the bubble, which
    // sits at their weighted middle and can be well off to one side of them.
    const opts = { duration: 0.6 };
    const splitZoom = Math.min(zoom, cap);
    if (fitZoom > splitZoom) map.flyToBounds(bounds, { ...pad, ...opts, maxZoom: splitZoom }); // split by then: no further
    else if (fitZoom <= mapZoom) map.flyTo(bounds.getCenter(), Math.min(mapZoom + 1, cap), opts); // fitting wouldn't zoom in
    else map.flyToBounds(bounds, { ...pad, ...opts, maxZoom: cap });

    // Landed at the cap with the devices still one bubble: fan it out there.
    const markers = cluster.getAllChildMarkers();
    map.once('moveend', () =>
        window.setTimeout(() => {
            if (Math.round(map.getZoom()) < cap) return;
            const shownAs = new Set(markers.map((m) => group.getVisibleParent(m)));
            const [only] = shownAs;
            if (shownAs.size === 1 && only && !markers.includes(only)) (only as L.MarkerCluster).spiderfy();
        }, 0),
    );
}

/**
 * A status-coloured pin as an HTML div icon (no external marker images -> CSP-clean). It carries
 * its device id so the view's right-click / long-press handler can tell which pin was hit, and
 * turns off the phone's own long-press callout so the device menu can have the gesture. On a
 * touch screen an invisible 32px area round the 14px dot takes the finger too; a mouse keeps to
 * the dot, so clicking the map right beside a pin (placing a device) still reaches the map.
 */
function pinIcon(status: DeviceStatus, id: number): L.DivIcon {
    const c = STATUS_COLOR[status] ?? STATUS_COLOR.unknown;
    return L.divIcon({
        className: '',
        html: `<span data-geo-device="${id}" style="position:relative;display:block;width:14px;height:14px;border-radius:50%;background:${c};box-shadow:0 0 0 3px rgba(0,0,0,0.45),0 0 8px 1px ${c}99;border:2px solid #0d0d11;-webkit-touch-callout:none;-webkit-user-select:none;user-select:none"><span class="absolute -inset-[9px] hidden rounded-full pointer-coarse:block"></span></span>`,
        iconSize: [14, 14],
        iconAnchor: [7, 7],
    });
}

/**
 * Geographic overlay (GitHub #11): devices on a real map by lat/lng. Drag a pin to move it,
 * or place an unplaced device by geocoding an address or clicking the map. Tiles come from the
 * configured provider (see mymate.map.tile_url).
 */
export function GeoView() {
    const isAdmin = useIsAdmin();
    const { data: config } = useMapConfig();
    const tilesLook = useMapTiles(config?.tiles);
    // Status changes arrive live; the feed is re-read only as a backup (Settings > Geo map).
    useMapChannel();
    const { data: geoDevices, isFetching: geoFetching } = useGeoDevices(config?.geo_refresh_seconds);
    // The closest the map zooms by itself (MYMATE_GEOMAP_AUTO_ZOOM_MAX); a ref for the map's own handlers.
    const autoZoomMax = config?.geo_auto_zoom_max ?? AUTO_ZOOM_MAX;
    const autoZoomMaxRef = useRef(autoZoomMax);
    autoZoomMaxRef.current = autoZoomMax;
    const { data: backhauls } = useBackhauls();
    const update = useUpdateDevice();
    const geocode = useGeocode();

    // Which layers are on (persisted across reloads, shared with the other geo renderers).
    const [layers, setLayers] = useState<LayerPrefs>(loadLayerPrefs);
    const toggleLayer = (key: keyof LayerPrefs) =>
        setLayers((prev) => {
            const next = { ...prev, [key]: !prev[key] };
            persistLayerPrefs(next);
            return next;
        });

    const mapRef = useRef<L.Map | null>(null);
    // Effects that draw on the map key off this, not mapRef: the map is created
    // asynchronously (once the config query resolves), and by then the device list -
    // usually cached from the topology view - has already settled, so ref-only
    // consumers would never re-run and the first open would show an unfitted,
    // pinless world map.
    const [mapReady, setMapReady] = useState(false);
    const containerRef = useRef<HTMLDivElement>(null);
    // Dark tiles (app.css .mm-tiles-dark) are switched on the container directly: Leaflet adds its
    // own classes to it (leaflet-container, leaflet-touch, ...), and a React className change
    // would overwrite them all, leaving a blank map until a reload. Keep its className fixed.
    useEffect(() => {
        containerRef.current?.classList.toggle('mm-tiles-dark', tilesLook.dark);
    }, [tilesLook.dark, config?.enabled]);
    const markersRef = useRef<Map<number, L.Marker>>(new Map());
    const clusterRef = useRef<L.MarkerClusterGroup | null>(null);
    const backhaulLayerRef = useRef<L.LayerGroup | null>(null);
    // The device awaiting a click-to-place: an unplaced one, or a placed one whose pin is being moved.
    const [placing, setPlacing] = useState<PlacingDevice | null>(null);
    const placingId = placing?.id ?? null;
    const [address, setAddress] = useState('');

    // The "Place devices" panel collapses to a list button in the corner. Your own collapse /
    // expand is remembered; picking a device to place also tucks the panel away so the map is
    // clear to click, and opens it again afterwards if it was open (ready for the next device).
    const [panelCollapsed, setPanelCollapsed] = useState(loadPlacePanelCollapsed);
    const reopenAfterPlacing = useRef(false);
    const setPanel = (collapsed: boolean) => {
        reopenAfterPlacing.current = false;
        setPanelCollapsed(collapsed);
        persistPlacePanelCollapsed(collapsed);
    };
    const startPlacing = (d: PlacingDevice) => {
        if (!panelCollapsed) {
            reopenAfterPlacing.current = true;
            setPanelCollapsed(true); // not remembered: it's for this placement only
        }
        setPlacing(d);
    };
    // `I` opens or closes Place devices (admins; nobody else has the panel), the same as its
    // collapse and list buttons, so it's remembered and cancels a reopen after placing. Opening
    // puts focus in its search (the effect below), so from there it's Esc that closes it, `i`
    // being typed. Not while typing, and not with a dialog or the Filter sheet over the map.
    const searchInput = useRef<HTMLInputElement>(null);
    const focusSearchOnOpen = useRef(false);
    useMapKeys((e) => {
        if ((e.key !== 'i' && e.key !== 'I') || e.repeat || !isAdmin) return false;
        if (!isUncovered(containerRef.current)) return false;
        focusSearchOnOpen.current = panelCollapsed;
        setPanel(!panelCollapsed);
        return true;
    });
    useEffect(() => {
        if (panelCollapsed || !focusSearchOnOpen.current) return;
        focusSearchOnOpen.current = false;
        // Not there while a device is being placed: the address box then has autoFocus instead.
        searchInput.current?.focus();
    }, [panelCollapsed]);

    const placed = useMemo(() => geoDevices ?? [], [geoDevices]);
    // Filter by status and type (remembered per browser). Only the devices that pass get pins,
    // so clusters, the cluster menu and Fit to view all work on what's shown.
    const [filter, setFilterState] = useState<GeoFilter>(loadGeoFilter);
    const setFilter = (f: GeoFilter) => { setFilterState(f); persistGeoFilter(f); };
    const visible = useMemo(() => (filterActive(filter) ? placed.filter((d) => passesFilter(d, filter)) : placed), [placed, filter]);
    // The device and cluster menus (right-click a pin or cluster, or long-press one on a phone).
    // The handlers live on the map container, so they read the current pins through a ref.
    // The pin a long press opened the menu for. An admin's pin is draggable, and the finger can
    // shift it a few pixels during the press: that drag is put back rather than saved.
    const pressedDeviceId = useRef<number | null>(null);
    const [menu, setMenu] = useState<{ kind: 'device'; target: GeoMenuTarget } | { kind: 'cluster'; target: GeoClusterTarget } | null>(null);
    const closeMenu = useCallback(() => {
        pressedDeviceId.current = null;
        setMenu(null);
    }, []);
    const placedById = useRef<Map<number, GeoDevice>>(new Map());
    placedById.current = useMemo(() => new Map(placed.map((d) => [d.id, d])), [placed]);
    // Which device each marker is, and which cluster each cluster bubble is (by the id its icon
    // carries), so a right-click or long-press on either can be resolved to devices.
    const markerDevice = useRef(new WeakMap<L.Marker, number>());
    // The name each pin's tooltip shows, so a rename or new alias updates it.
    const markerLabel = useRef(new WeakMap<L.Marker, string>());
    // A touch screen as the main pointer: pins don't drag there (see the marker sync below).
    const coarsePointer = useMemo(() => window.matchMedia?.('(pointer: coarse)').matches ?? false, []);
    // Each device's last status, so a change recolours its pin, redraws the cluster rings and pulses.
    const lastStatus = useRef(new Map<number, string>());
    // The pulses showing now, by pin (p{id}) or cluster bubble (c{stamp}).
    const pulses = useRef(new Map<string, { marker: L.Marker; down: boolean; at: number }>());
    // Back from a hidden tab: the reload that follows catches up on what happened meanwhile, and
    // that shouldn't replay as a burst of pulses. Set while hidden, cleared once that reload is in.
    const catchingUp = useRef(false);
    const catchUpFetchSeen = useRef(false);
    const clearPulses = () => {
        for (const p of pulses.current.values()) p.marker.remove();
        pulses.current.clear();
    };
    /**
     * Pulse a pin (`big` false) or cluster bubble red (down) or green (recovered), as its own
     * non-interactive marker in the pulse pane above the pins. A second change at the same spot
     * within PULSE_MERGE_MS joins the pulse there, turning it red if either went down.
     */
    // How long a pulse lasts (MYMATE_GEOMAP_ALERT_PULSE_MS); 0 means the server has them off.
    const pulseMs = config?.geo_pulse_ms ?? PULSE_DEFAULT_MS;
    const showPulse = (map: L.Map, key: string, at: L.LatLng, down: boolean, big: boolean) => {
        const now = performance.now();
        const cur = pulses.current.get(key);
        if (cur && now - cur.at < PULSE_MERGE_MS) {
            if (down && !cur.down) {
                cur.down = true;
                cur.marker.getElement()?.querySelector<HTMLElement>('.geo-pulse')?.style.setProperty('--c', STATUS_COLOR.down);
            }
            return;
        }
        if (!cur && pulses.current.size >= PULSE_MAX) return;
        cur?.marker.remove();
        const size = big ? 40 : 14;
        // As many rings as fit the length at about their natural pace, stretched to fill it exactly.
        const rings = Math.max(1, Math.round(pulseMs / PULSE_RING_MS));
        const icon = L.divIcon({
            className: '',
            iconSize: [size, size],
            iconAnchor: [size / 2, size / 2],
            html: `<div class="geo-pulse" style="--c:${down ? STATUS_COLOR.down : STATUS_COLOR.up};--grow:${big ? 2.1 : 3.4};--ring:${Math.round(pulseMs / rings)}ms;--rings:${rings};--len:${pulseMs}ms"></div>`,
        });
        const marker = L.marker(at, { icon, pane: 'geoPulse', interactive: false, keyboard: false }).addTo(map);
        const rec = { marker, down, at: now };
        pulses.current.set(key, rec);
        window.setTimeout(() => {
            marker.remove();
            if (pulses.current.get(key) === rec) pulses.current.delete(key);
        }, pulseMs + 100);
    };
    // The device just picked from search: a blue ring and its name for a few seconds.
    const found = useRef<L.Marker | null>(null);
    const clearFound = () => {
        found.current?.remove();
        found.current = null;
    };
    const ringFound = (map: L.Map, at: L.LatLng, label: string) => {
        clearFound();
        const icon = L.divIcon({ className: '', iconSize: [14, 14], iconAnchor: [7, 7], html: '<div class="geo-found"></div>' });
        const m = L.marker(at, { icon, pane: 'geoPulse', interactive: false, keyboard: false });
        m.bindTooltip(textLabel(label), { permanent: true, direction: 'top', offset: [0, -16] });
        m.addTo(map);
        found.current = m;
        window.setTimeout(() => {
            if (found.current === m) clearFound();
        }, FOUND_MS);
    };
    // Whether the map still shows the opening view (Fit to view's icon turns green once it
    // doesn't); fittingRef marks the moves Fit to view makes itself.
    const [fitted, setFitted] = useState(true);
    const fittingRef = useRef(false);
    // Devices with no coordinates anywhere up their chain, a page at a time from the server.
    // The list is one page, so a search goes to the server (name, IP, vendor, model) rather than
    // filtering what's loaded: that way it also finds devices past the first page.
    const [search, setSearch] = useState('');
    // Esc closes Place devices wherever focus is, and empties its search, through the shared
    // overlay stack, so anything opened on top of it (the Filter, Go to location, a device menu)
    // closes first. Remembered, like the collapse button.
    useEscapeToClose(() => {
        setSearch('');
        setPanel(true);
    }, isAdmin && !panelCollapsed);
    const query = useDebounced(search.trim());
    const searching = query !== '';
    const { data: unplacedPage, isPlaceholderData: listStale } = useDeviceList(
        { geo: 'unplaced', per_page: UNPLACED_PAGE, fields: 'summary', q: query || undefined },
        { enabled: isAdmin },
    );
    const unplaced = unplacedPage?.data ?? [];
    const listTotal = unplacedPage?.meta.total ?? 0; // matches while searching
    // The header and the collapsed badge always count every unplaced device, so while searching
    // that comes from its own one-row request.
    const { data: allUnplaced } = useDeviceList({ geo: 'unplaced', per_page: 1, fields: 'summary' }, { enabled: isAdmin && searching });
    const unplacedTotal = searching ? (allUnplaced?.meta.total ?? listTotal) : listTotal;
    // Enter takes the top match, but only once the list shows the results for what's typed.
    const resultsCurrent = query === search.trim() && !listStale;
    const placingRef = useRef<number | null>(null);
    placingRef.current = placingId;
    // A placement finished or was cancelled: put the panel back if picking the device tucked it away.
    useEffect(() => {
        if (placingId === null && reopenAfterPlacing.current) {
            reopenAfterPlacing.current = false;
            setPanelCollapsed(false);
        }
    }, [placingId]);

    // Admins: move a placed device's pin as if placing it (pick it, then click or tap the new spot).
    const movePin = isAdmin ? (d: GeoDevice) => startPlacing({ id: d.id, name: displayName(d) }) : undefined;

    const save = (id: number, lat: number, lng: number) =>
        update.mutate({ id, latitude: Number(lat.toFixed(7)), longitude: Number(lng.toFixed(7)) });

    // Init the Leaflet map once.
    useEffect(() => {
        const el = containerRef.current;
        if (!config?.enabled || !el || mapRef.current) return;
        // Leaflet's own +/- are replaced by GeoZoomControls (the Map page's zoom / fit pill), and its
        // keyboard handler by the same pill's keys: Leaflet's only listened once the map had been
        // clicked, and tripled its steps with Shift (so `+`, Shift+`=` on most layouts, zoomed 3 levels).
        const map = L.map(el, { center: [20, 0], zoom: 2, worldCopyJump: true, zoomControl: false, keyboard: false });
        // mm-map-tiles: inverted when the container has mm-tiles-dark (app.css); Leaflet puts it on the layer's container.
        L.tileLayer(config.tile_url, { attribution: config.attribution, maxZoom: 19, className: 'mm-map-tiles' }).addTo(map);
        mapRef.current = map;
        // Status pulses sit above the pins (markerPane is 600) and never take a click or a touch.
        const pulsePane = map.createPane('geoPulse');
        pulsePane.style.zIndex = '650';
        pulsePane.style.pointerEvents = 'none';

        // One cluster group holds every device marker. chunkedLoading keeps the main thread
        // free while thousands are added; spiderfy fans out the co-located devices at a site
        // when you click its cluster at max zoom.
        // The bubbles are the library's default look, plus the cluster's Leaflet id so the menu
        // handlers below can find which cluster was pressed among those on the map.
        const cluster = L.markerClusterGroup({
            chunkedLoading: true,
            maxClusterRadius: 48,
            spiderfyOnMaxZoom: true,
            // Clicking a cluster zooms in with room around it (zoomIntoCluster, below); the library
            // still spiderfies a cluster that doesn't split by max zoom.
            zoomToBoundsOnClick: false,
            iconCreateFunction: (c) => {
                const n = c.getChildCount();
                const id = L.Util.stamp(c);
                // A red ring when any device in it is down, so an outage shows at any zoom.
                const down = c.getAllChildMarkers().some((m) => {
                    const did = markerDevice.current.get(m);
                    return did !== undefined && placedById.current.get(did)?.status === 'down';
                });
                const ring = down ? 'box-shadow:0 0 0 2px #f43f5e;' : '';
                return L.divIcon({
                    html: `<div data-geo-cluster="${id}" style="${ring}-webkit-touch-callout:none;-webkit-user-select:none;user-select:none"><span>${n}</span></div>`,
                    className: `marker-cluster marker-cluster-${n < 10 ? 'small' : n < 100 ? 'medium' : 'large'}`,
                    iconSize: L.point(40, 40),
                });
            },
        });
        cluster.addTo(map);
        clusterRef.current = cluster;
        cluster.on('clusterclick clusterkeypress', (e: L.LeafletEvent) => {
            const key = (e as L.LeafletKeyboardEvent).originalEvent;
            if (e.type === 'clusterkeypress' && key?.key !== 'Enter') return;
            zoomIntoCluster(map, cluster, e.layer as L.MarkerCluster, map.getMaxZoom(), Math.min(map.getMaxZoom(), autoZoomMaxRef.current));
        });

        // Backhaul lines live in their own group, under the markers, so the toggle can add and
        // remove them without touching the cluster.
        backhaulLayerRef.current = L.layerGroup();
        setMapReady(true);

        // Right-click a pin or a cluster (or long-press it on a touch screen) for its menu.
        // Listening on the container in the capture phase catches pins inside clusters and
        // spiderfied fans too, and runs before the marker's own drag handling sees the touch.
        type Hit = { kind: 'device'; device: GeoDevice } | { kind: 'cluster'; devices: GeoDevice[] };
        // A cluster bubble showing on the map, by its Leaflet id. Looked up when pressed rather than
        // kept in a list, which would only grow as the clusters are rebuilt.
        const clusterOnMap = (id: number): L.MarkerCluster | undefined => {
            let hit: L.MarkerCluster | undefined;
            map.eachLayer((l) => {
                if (!hit && l instanceof L.MarkerCluster && L.Util.stamp(l) === id) hit = l;
            });
            return hit;
        };
        const hitAt = (target: EventTarget | null): Hit | null => {
            if (!(target instanceof Element)) return null;
            const pin = target.closest('[data-geo-device]');
            if (pin) {
                const device = placedById.current.get(Number(pin.getAttribute('data-geo-device')));
                return device ? { kind: 'device', device } : null;
            }
            const bubble = target.closest('[data-geo-cluster]');
            const group = bubble ? clusterOnMap(Number(bubble.getAttribute('data-geo-cluster'))) : undefined;
            if (!group) return null;
            const devices: GeoDevice[] = [];
            for (const m of group.getAllChildMarkers()) {
                const id = markerDevice.current.get(m);
                const d = id !== undefined ? placedById.current.get(id) : undefined;
                if (d) devices.push(d);
            }
            return devices.length ? { kind: 'cluster', devices } : null;
        };
        const openMenu = (hit: Hit, clientX: number, clientY: number, sheet: boolean) => {
            const rect = el.getBoundingClientRect();
            const at = { x: clientX - rect.left, y: clientY - rect.top, width: rect.width, height: rect.height, sheet };
            setMenu(hit.kind === 'device' ? { kind: 'device', target: { device: hit.device, ...at } } : { kind: 'cluster', target: { devices: hit.devices, ...at } });
        };
        // A finger that lands just beside a pin (a miss on a 14px dot) still means that pin: the
        // nearest one on screen within PIN_REACH, if it isn't hidden in a cluster.
        const nearestPin = (clientX: number, clientY: number): Hit | null => {
            const rect = el.getBoundingClientRect();
            const at = L.point(clientX - rect.left, clientY - rect.top);
            let best: { id: number; dist: number } | null = null;
            for (const [id, m] of markersRef.current) {
                if (!m.getElement() || cluster.getVisibleParent(m) !== m) continue;
                const dist = map.latLngToContainerPoint(m.getLatLng()).distanceTo(at);
                if (dist <= PIN_REACH && (!best || dist < best.dist)) best = { id, dist };
            }
            const device = best ? placedById.current.get(best.id) : undefined;
            return device ? { kind: 'device', device } : null;
        };
        // The press also listens on the element the finger came down on: if a status update
        // redraws that pin mid-press, the element leaves the page and the finger's later events
        // go to it alone, never reaching the map's own listeners.
        let press: { timer: number; x: number; y: number; target: EventTarget | null } | null = null;
        let pressedAt = 0;
        let pressFired = false; // this touch opened the menu
        const unfollow = (target: EventTarget | null) => {
            target?.removeEventListener('touchmove', onTouchMove as EventListener);
            target?.removeEventListener('touchend', onTouchEnd as EventListener);
            target?.removeEventListener('touchcancel', cancelPress);
        };
        const cancelPress = () => {
            if (!press) return;
            window.clearTimeout(press.timer);
            unfollow(press.target);
            press = null;
        };
        // Lifting the finger after a long press would otherwise "click" whatever is now under
        // it - the sheet's backdrop - and close the menu straight away.
        const onTouchEnd = (e: TouchEvent) => {
            if (pressFired) e.preventDefault();
            pressFired = false;
            unfollow(e.target);
            cancelPress();
        };
        const onContextMenu = (e: MouseEvent) => {
            const hit = hitAt(e.target);
            if (!hit) return;
            e.preventDefault();
            e.stopPropagation();
            // Android also fires contextmenu after a long press; the press already opened it.
            if (Date.now() - pressedAt < 1000 || placingRef.current != null) return;
            const touch = (e as PointerEvent).pointerType === 'touch' || window.matchMedia('(hover: none)').matches;
            openMenu(hit, e.clientX, e.clientY, touch);
        };
        function onTouchStart(e: TouchEvent) {
            cancelPress();
            pressFired = false;
            pressedDeviceId.current = null;
            if (e.touches.length !== 1 || placingRef.current != null) return;
            const { clientX, clientY } = e.touches[0];
            // A cluster bubble is what it says; for pins, the nearest dot wins (two pins' touch
            // areas can overlap in a spiderfied fan, and the top one isn't always the one meant).
            const direct = hitAt(e.target);
            const hit = direct?.kind === 'cluster' ? direct : (nearestPin(clientX, clientY) ?? direct);
            if (!hit) return;
            const target = e.target;
            target?.addEventListener('touchmove', onTouchMove as EventListener, { passive: true });
            target?.addEventListener('touchend', onTouchEnd as EventListener, { passive: false });
            target?.addEventListener('touchcancel', cancelPress);
            press = {
                x: clientX,
                y: clientY,
                target,
                timer: window.setTimeout(() => {
                    // Keep following the finger (for touchend) until it lifts.
                    if (press) press.timer = 0;
                    pressFired = true;
                    pressedAt = Date.now();
                    if (hit.kind === 'device') pressedDeviceId.current = hit.device.id;
                    openMenu(hit, clientX, clientY, true);
                }, LONG_PRESS_MS),
            };
        }
        function onTouchMove(e: TouchEvent) {
            const t = e.touches[0];
            if (press && press.timer && t && Math.hypot(t.clientX - press.x, t.clientY - press.y) > LONG_PRESS_SLOP) cancelPress();
        }
        el.addEventListener('contextmenu', onContextMenu, true);
        el.addEventListener('touchstart', onTouchStart, { capture: true, passive: true });
        el.addEventListener('touchmove', onTouchMove, { capture: true, passive: true });
        el.addEventListener('touchend', onTouchEnd, { capture: true, passive: false });
        el.addEventListener('touchcancel', cancelPress, true);
        // A moving map would leave the desktop menu pointing at the wrong spot.
        map.on('movestart', () => {
            setMenu((m) => (m && !m.target.sheet ? null : m));
            // Any move that isn't Fit to view's own takes the map away from the opening view.
            if (!fittingRef.current) setFitted(false);
        });
        map.on('moveend', () => { fittingRef.current = false; });
        // Clusters regroup on zoom, so a pulse (or the search ring) would be left where a bubble used to be.
        map.on('zoomstart', clearPulses);
        map.on('zoomstart', clearFound);

        // Click the map to drop the device currently being placed.
        map.on('click', (e: L.LeafletMouseEvent) => {
            const id = placingRef.current;
            if (id != null) {
                save(id, e.latlng.lat, e.latlng.lng);
                setPlacing(null);
            }
        });

        return () => {
            cancelPress();
            el.removeEventListener('contextmenu', onContextMenu, true);
            el.removeEventListener('touchstart', onTouchStart, true);
            el.removeEventListener('touchmove', onTouchMove, true);
            el.removeEventListener('touchend', onTouchEnd, true);
            el.removeEventListener('touchcancel', cancelPress, true);
            setMenu(null);
            clearPulses();
            clearFound();
            map.remove();
            mapRef.current = null;
            clusterRef.current = null;
            backhaulLayerRef.current = null;
            markersRef.current.clear();
            setMapReady(false);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [config?.enabled]);

    // Sync markers (inside the cluster group) to the placed devices. Add/remove go through the
    // cluster group so it re-clusters incrementally rather than redrawing the whole fleet.
    useEffect(() => {
        const cluster = clusterRef.current;
        if (!cluster) return;
        const seen = new Set<number>();
        const toAdd: L.Marker[] = [];
        // Pins whose status changed: only the clusters holding them need their rings redrawn.
        const refresh: L.Marker[] = [];

        // What changed status since the last pass, across every placed device (shown or filtered
        // out): those pins get their new colour, the cluster rings are redrawn, and a real up <->
        // down flip pulses. A device seen for the first time (the first load) doesn't count.
        const restyle = new Set<number>();
        const flips = new Map<number, boolean>(); // device id -> went down (false: recovered)
        for (const d of placed) {
            const prev = lastStatus.current.get(d.id);
            if (prev === d.status) continue;
            if (prev !== undefined) {
                restyle.add(d.id);
                if ((prev === 'up' && d.status === 'down') || (prev === 'down' && d.status === 'up')) flips.set(d.id, d.status === 'down');
            }
            lastStatus.current.set(d.id, d.status);
        }
        // Pulse only what you're there to see: not in a hidden tab, nor the catch-up after one.
        const map = mapRef.current;
        const pulsing = flips.size > 0 && map !== null && pulseMs > 0 && layers.pulse && layers.sites && document.visibilityState === 'visible' && !catchingUp.current;
        // A flip shows on its pin when that's on screen, otherwise on the cluster bubble it's in;
        // nothing when it's off screen.
        const pulseAt = (id: number, marker: L.Marker) => {
            const parent = cluster.getVisibleParent(marker);
            if (!parent || !map) return;
            const big = parent !== marker;
            showPulse(map, big ? `c${L.Util.stamp(parent)}` : `p${id}`, parent.getLatLng(), flips.get(id) === true, big);
        };

        for (const d of visible) {
            seen.add(d.id);
            const pos: L.LatLngExpression = [d.lat, d.lng];
            let marker = markersRef.current.get(d.id);
            if (!marker) {
                // On a touch screen pins don't drag: the enlarged touch area would let a finger
                // resting on one move it by accident. Admins move one there with the menu's Move pin.
                const label = displayName(d);
                marker = L.marker(pos, { icon: pinIcon(d.status, d.id), draggable: isAdmin && !coarsePointer, title: label });
                marker.bindTooltip(textLabel(label), { direction: 'top', offset: [0, -8] });
                markerLabel.current.set(marker, label);
                const m = marker;
                let dragFrom = m.getLatLng();
                m.on('dragstart', () => { dragFrom = m.getLatLng(); });
                m.on('dragend', () => {
                    // A long press that opened the menu isn't a move, however much the finger shifted.
                    if (pressedDeviceId.current === d.id) {
                        m.setLatLng(dragFrom);
                        return;
                    }
                    const p = m.getLatLng();
                    save(d.id, p.lat, p.lng);
                });
                // While placing a device, a click on a pin (or a tap inside its touch area) places
                // it there, as a click on the map beside it would.
                m.on('click', (e: L.LeafletMouseEvent) => {
                    const placingId = placingRef.current;
                    const map = mapRef.current;
                    if (placingId == null || !map) return;
                    const at = map.mouseEventToLatLng(e.originalEvent);
                    save(placingId, at.lat, at.lng);
                    setPlacing(null);
                });
                markersRef.current.set(d.id, marker);
                markerDevice.current.set(marker, d.id);
                toAdd.push(marker);
            } else {
                // Only touch what changed: setIcon swaps the pin's element, and doing that to every
                // pin on each update would pull it from under a finger mid-press.
                if (!marker.getLatLng().equals(pos)) marker.setLatLng(pos);
                if (restyle.has(d.id)) {
                    marker.setIcon(pinIcon(d.status, d.id));
                    refresh.push(marker);
                }
                // Renamed (or given an alias) since the pin was made.
                const label = displayName(d);
                if (markerLabel.current.get(marker) !== label) {
                    markerLabel.current.set(marker, label);
                    marker.options.title = label;
                    marker.getElement()?.setAttribute('title', label);
                    marker.setTooltipContent(textLabel(label));
                }
            }
        }
        if (toAdd.length) cluster.addLayers(toAdd);

        // Drop markers for devices no longer placed, or now hidden by the filter.
        const toRemove: L.Marker[] = [];
        for (const [id, marker] of markersRef.current) {
            if (!seen.has(id)) {
                // Down only, and it just recovered: pulse green where it was before it goes.
                if (pulsing && flips.has(id)) pulseAt(id, marker);
                toRemove.push(marker);
                markersRef.current.delete(id);
            }
        }
        if (toRemove.length) cluster.removeLayers(toRemove);
        if (refresh.length) cluster.refreshClusters(refresh);
        // The rest pulse once the cluster group has placed any new pins and redrawn its bubbles.
        if (pulsing) {
            window.setTimeout(() => {
                for (const id of flips.keys()) {
                    const marker = seen.has(id) ? markersRef.current.get(id) : undefined;
                    if (marker) pulseAt(id, marker);
                }
            }, 0);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [visible, isAdmin, mapReady]);

    // A hidden tab starts a catch-up: whatever the next reload finds happened while you were away,
    // so it changes colour without pulsing. It ends once that reload is in, or soon after you're
    // back if no reload comes (the feed was fresh).
    useEffect(() => {
        let fallback = 0;
        const onVisibility = () => {
            window.clearTimeout(fallback);
            if (document.visibilityState === 'hidden') {
                catchingUp.current = true;
                catchUpFetchSeen.current = false;
                return;
            }
            fallback = window.setTimeout(() => {
                if (!catchUpFetchSeen.current) catchingUp.current = false;
            }, 1500);
        };
        document.addEventListener('visibilitychange', onVisibility);
        return () => {
            window.clearTimeout(fallback);
            document.removeEventListener('visibilitychange', onVisibility);
        };
    }, []);
    useEffect(() => {
        if (!catchingUp.current || document.visibilityState !== 'visible') return;
        if (geoFetching) catchUpFetchSeen.current = true;
        else if (catchUpFetchSeen.current) catchingUp.current = false;
    }, [geoFetching]);
    // Pulse turned off (here, or for everyone on the server), or the pins hidden: take away any still showing.
    useEffect(() => {
        if (!layers.pulse || !layers.sites || pulseMs === 0) clearPulses();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [layers.pulse, layers.sites, pulseMs]);

    // Device-layer toggle: the cluster group leaves/joins the map whole. The markers inside it
    // stay synced by the effect above either way, so re-enabling is instant.
    useEffect(() => {
        const map = mapRef.current;
        const cluster = clusterRef.current;
        if (!map || !cluster) return;
        if (layers.sites && !map.hasLayer(cluster)) cluster.addTo(map);
        if (!layers.sites && map.hasLayer(cluster)) map.removeLayer(cluster);
    }, [layers.sites, mapReady]);

    // Backhaul lines: site-to-site links from the OSS backbone topology, drawn under the
    // markers - solid for fiber, dashed for wireless (matching the vector renderer). Rebuilt
    // whole on data change; the topology is a few hundred lines at most, so that's cheap.
    useEffect(() => {
        const map = mapRef.current;
        const group = backhaulLayerRef.current;
        if (!map || !group) return;
        group.clearLayers();
        if (layers.backhauls) {
            for (const l of backhauls ?? []) {
                const wireless = l.media_type === 'wireless';
                group.addLayer(L.polyline(
                    [[l.a[1], l.a[0]], [l.b[1], l.b[0]]], // feed is [lng, lat]
                    wireless
                        ? { color: '#8b9cb3', weight: 1.5, opacity: 0.55, dashArray: '4 3', interactive: false }
                        : { color: '#5b8def', weight: 1.5, opacity: 0.6, interactive: false },
                ));
            }
            if (!map.hasLayer(group)) group.addTo(map);
        } else if (map.hasLayer(group)) {
            map.removeLayer(group);
        }
    }, [backhauls, layers.backhauls, mapReady]);

    // The opening view: every placed device in sight (no closer than street level), or the whole
    // world when nothing is placed. Fit to view goes back to it, animated, recomputed from the pins
    // as they are now - so it lands where a reload would.
    const fitAll = (animate: boolean) => {
        const map = mapRef.current;
        if (!map) return;
        fittingRef.current = true;
        setFitted(true);
        // moveend clears this; if the map was already there nothing moves, so clear it anyway.
        window.setTimeout(() => { fittingRef.current = false; }, animate ? 1000 : 0);
        // What's shown, so "Down only" then Fit to view zooms to just the down devices.
        const pins = visible.length ? visible : placed;
        if (pins.length === 0) {
            if (animate) map.flyTo([20, 0], 2, { duration: 0.6 });
            else map.setView([20, 0], 2);
            return;
        }
        const bounds = L.latLngBounds(pins.map((d) => [d.lat, d.lng] as L.LatLngExpression));
        const maxZoom = Math.min(14, autoZoomMax);
        if (animate) map.flyToBounds(bounds, { padding: [60, 60], maxZoom, duration: 0.6 });
        else map.fitBounds(bounds, { padding: [60, 60], maxZoom });
    };

    /**
     * A device picked from search: fly in until it's its own pin (the zoom its cluster splits at,
     * and at least street level), fan out the spot if it shares one with others, then ring it.
     * The same steps as the cluster library's zoomToShowLayer, but flying, like the rest here.
     */
    const goToDevice = (id: number) => {
        const map = mapRef.current;
        const cluster = clusterRef.current;
        if (!map || !cluster) return;
        if (!layers.sites) toggleLayer('sites'); // the pins have to be on the map to find one
        const marker = markersRef.current.get(id);
        const device = placedById.current.get(id);
        if (!marker || !device) return;
        // The cluster it sits in (a library internal; without it, the zoom below is just street level).
        const parent = internals((marker as unknown as { __parent?: unknown }).__parent);
        const maxZoom = map.getMaxZoom();
        // Where it leaves its cluster, at least 15, but never past the auto-zoom ceiling (it fans
        // out there instead); if you've zoomed in further yourself, it stays at your zoom.
        const cap = Math.min(maxZoom, autoZoomMaxRef.current);
        const zoom = Math.max(Math.round(map.getZoom()), Math.min(cap, Math.max(parent ? parent._zoom + 1 : 0, Math.min(15, cap))));
        let done = false;
        const arrive = () => {
            if (done) return;
            done = true;
            const shownAs = cluster.getVisibleParent(marker);
            const label = displayName(device);
            if (shownAs && shownAs !== marker) {
                // Still grouped at the deepest zoom: devices at one spot. Fan them out first.
                cluster.once('spiderfied', () => ringFound(map, marker.getLatLng(), label));
                (shownAs as L.MarkerCluster).spiderfy();
            } else ringFound(map, marker.getLatLng(), label);
        };
        clearFound();
        map.once('moveend', () => window.setTimeout(arrive, 0));
        window.setTimeout(arrive, 2000); // in case nothing moved
        map.flyTo(marker.getLatLng(), zoom, { duration: 0.8 });
    };

    // Fit to the placed devices the first time there are any.
    const fittedOnce = useRef(false);
    useEffect(() => {
        if (!mapRef.current || fittedOnce.current || placed.length === 0) return;
        fittedOnce.current = true;
        fitAll(false);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [placed, mapReady]);

    async function placeByAddress(device: PlacingDevice) {
        if (address.trim() === '') return;
        const hit = await geocode.mutateAsync(address.trim());
        if (!hit) { pushToast({ title: 'No match for that address', tone: 'down' }); return; }
        save(device.id, hit.lat, hit.lng);
        setPlacing(null);
        setAddress('');
        mapRef.current?.flyTo([hit.lat, hit.lng], 14);
    }

    if (config && !config.enabled) {
        return (
            <div className="grid h-full place-items-center p-8 text-center">
                <div className="max-w-sm">
                    <MapPin weight="light" className="mx-auto h-8 w-8 text-white/30" />
                    <p className="mt-3 text-sm font-medium text-white/70">Geographic overlay is disabled</p>
                    <p className="mt-1 text-xs text-white/40">Set a tile URL (MYMATE_MAP_TILE_URL) to enable it.</p>
                </div>
            </div>
        );
    }

    return (
        // data-map-keys: the map shortcuts work while focus is anywhere on this page (a toolbar
        // button just clicked, say), as well as on nothing; never in its search boxes.
        <div data-map-keys className="relative flex h-full">
            <ShortcutHelp view="geoPage" />
            {/* No text selection or callout on the map: a long press beside a pin would otherwise
                start iOS's text selection (on the attribution, the only text there), which
                cancels the press before the device menu opens. */}
            <div ref={containerRef} className="mm-map-backdrop h-full flex-1 select-none bg-surface [-webkit-touch-callout:none]" style={{ zIndex: 0 }} />

            <GeoZoomControls map={mapReady ? mapRef.current : null} fitted={fitted} onFit={() => fitAll(true)} />
            {filterActive(filter) && placed.length > 0 && <GeoFilterBar shown={visible.length} total={placed.length} onClear={() => setFilter(NO_FILTER)} />}

            {/* Layer toggles - what's on the map is a matter of what the operator is doing.
                Layers on this page: the map container is zIndex 0, which keeps Leaflet's own panes
                (400+) inside it, so the overlays only need to clear 0. Controls are z-10; this
                toolbar and the device/cluster menus are z-30, so the phone Filter sheet it holds
                still covers the top bar (z-20), and everything stays under the nav drawer (z-40). */}
            <div className="absolute bottom-4 left-3 z-30 flex items-center gap-1.5">
                {/* Go to an address or a latitude/longitude. */}
                <GoToLocation
                    map={mapReady ? mapRef.current : null}
                    geocoderEnabled={!!config?.geocoder_enabled}
                    devices={visible}
                    allDevices={placed}
                    onPickDevice={goToDevice}
                    onPlaceDevice={isAdmin ? startPlacing : undefined}
                    zoomMax={autoZoomMax}
                />
                <GeoFilterButton devices={placed} filter={filter} onChange={setFilter} shown={visible.length} />
                {/* Map settings for this browser: the tiles look (Light / Dark / Theme) and Pulse,
                    which is left out when the server has pulses off (MYMATE_GEOMAP_ALERT_PULSE_MS=0). */}
                <MapTilesControl
                    tiles={tilesLook}
                    pulse={pulseMs > 0 ? { on: layers.pulse, onToggle: () => toggleLayer('pulse'), disabled: !layers.sites } : undefined}
                />
                <LayerToggle label="Devices" on={layers.sites} onClick={() => toggleLayer('sites')} title="Show device markers" />
                <LayerToggle label="Backhauls" on={layers.backhauls} onClick={() => toggleLayer('backhauls')} title="Show site-to-site backhaul lines" />
            </div>

            {/* Placement panel (admin) - place devices that have no coordinates yet. */}
            {isAdmin && panelCollapsed && (
                // Collapsed: a list button in the corner with the unplaced count, or - while a
                // device waits to be dropped - a pill naming it. Either one opens the panel.
                <button
                    type="button"
                    onClick={() => setPanel(false)}
                    aria-label={placing ? `Placing ${placing.name} - show Place devices` : `Show Place devices (${unplacedTotal} unplaced)`}
                    title={placing ? `Placing ${placing.name} - tap the map to drop it (${keyHint('placePanel')} shows the list)` : `Place devices (${keyHint('placePanel')})`}
                    className={`absolute right-3 top-3 z-10 flex h-11 items-center justify-center gap-2 rounded-full bg-surface/95 text-white/80 shadow-[0_10px_30px_-10px_rgba(0,0,0,0.9)] ring-1 backdrop-blur-xl transition-colors hover:text-white ${
                        placing ? 'max-w-[calc(100vw-1.5rem)] pl-3 pr-3.5 ring-emerald-400/45' : 'w-11 ring-white/15'
                    }`}
                >
                    <ListBullets weight="bold" className="h-5 w-5 shrink-0" />
                    {placing ? (
                        <span className="truncate text-xs font-semibold text-emerald-200">Placing {placing.name}</span>
                    ) : (
                        unplacedTotal > 0 && (
                            <span className="absolute -right-1 -top-1 grid h-[18px] min-w-[18px] place-items-center rounded-full bg-amber-500 px-1 text-[10px] font-bold text-amber-950 ring-2 ring-surface">
                                {unplacedTotal > 999 ? '999+' : unplacedTotal}
                            </span>
                        )
                    )}
                </button>
            )}
            {isAdmin && !panelCollapsed && (
                // Wider from tablets up so long device names fit; phones keep the narrow panel.
                <div className="absolute right-3 top-3 z-10 w-72 max-w-[calc(100vw-1.5rem)] sm:w-80 lg:w-[26rem] rounded-2xl bg-surface/95 p-3 ring-1 ring-white/10 backdrop-blur-xl">
                    <div className="flex items-center gap-2 px-1">
                        <span className="text-xs font-semibold text-white/80">Place devices</span>
                        <span className="flex-1 text-[11px] text-white/40">
                            {searching ? (
                                <>
                                    <span className="font-semibold text-emerald-300">{listTotal}</span> of {unplacedTotal} unplaced
                                </>
                            ) : (
                                `${unplacedTotal} unplaced`
                            )}
                        </span>
                        <button
                            type="button"
                            onClick={() => setPanel(true)}
                            aria-label="Collapse Place devices"
                            title={`Collapse (${keyHint('placePanel')})`}
                            className="-my-1.5 -mr-1.5 grid h-9 w-9 place-items-center rounded-lg text-white/40 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-white/80"
                        >
                            <CaretDoubleRight weight="bold" className="h-4 w-4" />
                        </button>
                    </div>
                    {placingId != null ? (
                        <div className="mt-2 space-y-2">
                            <p className="px-1 text-[11px] leading-snug text-emerald-300/90">
                                Click or tap the map to drop <span className="font-semibold">{placing?.name}</span>, or find an address:
                            </p>
                            {config?.geocoder_enabled && (
                                <div className="flex items-center gap-1.5 rounded-lg bg-white/[0.04] px-2 py-1.5 ring-1 ring-white/10">
                                    <MagnifyingGlass weight="bold" className="h-3.5 w-3.5 shrink-0 text-white/40" />
                                    <input
                                        autoFocus
                                        value={address}
                                        onChange={(e) => setAddress(e.target.value)}
                                        onKeyDown={(e) => { if (e.key === 'Enter') { if (placing) placeByAddress(placing); } }}
                                        placeholder="Address or place"
                                        className="w-full bg-transparent text-sm text-white outline-none placeholder:text-white/30"
                                    />
                                </div>
                            )}
                            <button onClick={() => { setPlacing(null); setAddress(''); }} className="flex items-center gap-1 px-1 text-[11px] text-white/45 hover:text-white/80">
                                <X weight="bold" className="h-3 w-3" /> Cancel
                            </button>
                        </div>
                    ) : (
                        <>
                            {/* Search: kept while a device is placed, so a run of similar names
                                (ap-floor3-...) is quick. Esc closes the panel and clears it (above). */}
                            <div className="relative mt-2">
                                <MagnifyingGlass weight="bold" className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-white/40" />
                                <input
                                    ref={searchInput}
                                    type="search"
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') {
                                            e.preventDefault();
                                            if (searching && resultsCurrent && unplaced[0]) startPlacing(unplaced[0]);
                                        }
                                    }}
                                    placeholder="Search name or IP"
                                    aria-label="Search unplaced devices"
                                    autoComplete="off"
                                    spellCheck={false}
                                    className="w-full rounded-lg bg-white/[0.04] py-1.5 pl-8 pr-8 text-base text-white ring-1 ring-white/10 outline-none transition placeholder:text-white/30 focus:ring-emerald-400/45 sm:text-[13px] [&::-webkit-search-cancel-button]:hidden"
                                />
                                {search !== '' && (
                                    <button
                                        type="button"
                                        onClick={() => setSearch('')}
                                        aria-label="Clear search"
                                        className="absolute right-1 top-1/2 grid h-7 w-7 -translate-y-1/2 place-items-center rounded-md text-white/40 hover:bg-white/5 hover:text-white/80"
                                    >
                                        <X weight="bold" className="h-3 w-3" />
                                    </button>
                                )}
                            </div>
                            <ul className="mt-2 max-h-72 space-y-0.5 overflow-auto">
                                {unplaced.length === 0 ? (
                                    <li className="px-2 py-3 text-center text-[11px] text-white/35">
                                        {searching ? `No unplaced devices match "${query}".` : 'Every device is placed.'}
                                    </li>
                                ) : (
                                    unplaced.map((d, i) => {
                                        // Status as of when the list loaded (it reloads on search, placing
                                        // and reopening). Spelled out after the IP when it isn't up, so the
                                        // dot's colour is never the only signal.
                                        const issue = d.status !== 'up' ? d.status : null;
                                        const detail = [d.mgmt_ip, issue].filter(Boolean).join(' - ');
                                        return (
                                            <li key={d.id}>
                                                {/* The name gets the whole row (wrapping to a second line rather
                                                    than cut off), with the IP under it; the tooltip has both in full. */}
                                                <button
                                                    onClick={() => startPlacing(d)}
                                                    title={detail ? `${d.name} (${detail})` : d.name}
                                                    className={`flex w-full items-start gap-2 rounded-lg px-2 py-1.5 text-left text-sm text-white/80 transition-colors hover:bg-white/5 ${
                                                        searching && i === 0 ? 'bg-white/[0.04] ring-1 ring-emerald-400/25' : ''
                                                    }`}
                                                >
                                                    <span className="mt-0.5 grid h-3.5 w-3.5 shrink-0 place-items-center">
                                                        <StatusDot status={d.status} />
                                                    </span>
                                                    <span className="flex min-w-0 flex-1 flex-col gap-px">
                                                        <span className="line-clamp-2 leading-snug [overflow-wrap:anywhere]">
                                                            <Highlight text={d.name} query={query} />
                                                        </span>
                                                        {detail && (
                                                            <span className="font-mono text-[10px] text-white/35">
                                                                {d.mgmt_ip && <Highlight text={d.mgmt_ip} query={query} />}
                                                                {issue && (
                                                                    <span className={issue === 'down' ? 'text-rose-300/80' : ''}>
                                                                        {d.mgmt_ip ? ' - ' : ''}{issue}
                                                                    </span>
                                                                )}
                                                            </span>
                                                        )}
                                                    </span>
                                                </button>
                                            </li>
                                        );
                                    })
                                )}
                            </ul>
                            {(searching ? listTotal > 0 : listTotal > UNPLACED_PAGE) && (
                                <p className="mt-1.5 border-t border-white/[0.06] px-1.5 pt-1.5 text-[11px] text-white/35">
                                    {!searching
                                        ? `Showing ${UNPLACED_PAGE} of ${listTotal}. Search to find the rest.`
                                        : listTotal > UNPLACED_PAGE
                                          ? `Showing the first ${UNPLACED_PAGE} of ${listTotal} matches. Keep typing to narrow it.`
                                          : 'Enter places the top match. Esc clears.'}
                                </p>
                            )}
                        </>
                    )}
                </div>
            )}

            {menu?.kind === 'device' && <GeoDeviceMenu target={menu.target} onClose={closeMenu} onMove={movePin} />}
            {menu?.kind === 'cluster' && <GeoClusterMenu target={menu.target} onClose={closeMenu} onMove={movePin} />}
        </div>
    );
}

/** `text` with the part matching the search (the server's case-insensitive "contains") picked out. */
function Highlight({ text, query }: { text: string; query: string }) {
    const at = query === '' ? -1 : text.toLowerCase().indexOf(query.toLowerCase());
    if (at < 0) return <>{text}</>;
    return (
        <>
            {text.slice(0, at)}
            <mark className="rounded-sm bg-emerald-400/20 px-px text-emerald-100">{text.slice(at, at + query.length)}</mark>
            {text.slice(at + query.length)}
        </>
    );
}
