import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import L from 'leaflet';
import { MagnifyingGlass } from '@phosphor-icons/react';
import { useGeocode } from '../api/geo';
import { parseCoords } from '../lib/parseCoords';
import { textLabel } from '../lib/textLabel';
import { useDebounced, useDeviceList } from '../../devices/api/getDevices';
import { displayName } from '../../../lib/deviceName';
import type { Device } from '../../../types';
import type { GeoDevice } from '../api/sites';
import { useEscapeToClose } from '../../../lib/useEscapeToClose';

const RECENT_KEY = 'mymate.geo.gotoRecent';
const RECENT_MAX = 4;
/** Zoom for coordinates (about street level) and for an address (the placing box's level). */
const COORD_ZOOM = 16;
const ADDRESS_ZOOM = 14;
/** How many device matches to list (past that, a note asks for more letters), and how many
 *  not-yet-placed ones under them. */
const DEVICE_MAX = 255;
const UNPLACED_MAX = 3;
const STATUS_DOT: Record<string, string> = { up: 'bg-emerald-400', down: 'bg-rose-500', unknown: 'bg-zinc-500' };

function loadRecent(): string[] {
    try {
        const v: unknown = JSON.parse(window.localStorage.getItem(RECENT_KEY) ?? '[]');
        return Array.isArray(v) ? v.filter((x): x is string => typeof x === 'string').slice(0, RECENT_MAX) : [];
    } catch {
        return [];
    }
}

const foundIcon = () =>
    L.divIcon({
        className: '',
        iconSize: [26, 34],
        iconAnchor: [13, 33],
        html:
            '<svg width="26" height="34" viewBox="0 0 26 34"><path d="M13 33C5 22 1 17 1 12a12 12 0 0 1 24 0c0 5-4 10-12 21z" fill="#fbbf24" stroke="#0a0d0f" stroke-width="2"/><circle cx="13" cy="12" r="4.5" fill="#0a0d0f"/></svg>',
    });

const matches = (d: { name: string; alias?: string | null; mgmt_ip: string | null }, n: string) =>
    [d.name, d.alias, d.mgmt_ip].some((f) => f?.toLowerCase().includes(n));

/** The part of `text` that matched, in green. */
function Hit({ text, n }: { text: string; n: string }): ReactNode {
    const i = n ? text.toLowerCase().indexOf(n) : -1;
    if (i < 0) return text;
    return (
        <>
            {text.slice(0, i)}
            <span className="font-semibold text-emerald-300">{text.slice(i, i + n.length)}</span>
            {text.slice(i + n.length)}
        </>
    );
}

type Item =
    | { kind: 'device'; device: GeoDevice }
    | { kind: 'unplaced'; device: Device }
    | { kind: 'place'; query: string };

/**
 * Search on the Geo map (bottom left): a device by name, alias or IP, an address, or a
 * latitude/longitude. Devices are matched in the browser against what the map shows (the filter
 * applies; a note counts matches it hides), plus a few not yet placed (Place it for admins).
 * Picking a device hands it to the page, which flies there and rings it. Coordinates are read in
 * the browser (parseCoords); an address goes through the server's geocoder, which may be switched
 * off (MYMATE_MAP_GEOCODER_URL empty). Clicking the dropped marker removes it. "/" opens it.
 */
export function GoToLocation({
    map,
    geocoderEnabled,
    devices,
    allDevices,
    onPickDevice,
    onPlaceDevice,
    zoomMax = COORD_ZOOM,
}: {
    map: L.Map | null;
    geocoderEnabled: boolean;
    /** The devices the map shows (after the filter). */
    devices: GeoDevice[];
    /** Every placed device, to count matches the filter hides. */
    allDevices: GeoDevice[];
    onPickDevice: (id: number) => void;
    /** Admins: start placing a device that has no location yet. */
    onPlaceDevice?: (d: Device) => void;
    /** The closest it flies by itself (MYMATE_GEOMAP_AUTO_ZOOM_MAX). */
    zoomMax?: number;
}) {
    const geocode = useGeocode();
    const [open, setOpen] = useState(false);
    const [text, setText] = useState('');
    const [hl, setHl] = useState(0);
    const [message, setMessage] = useState<{ text: string; tone: 'ok' | 'err' } | null>(null);
    const [recent, setRecent] = useState<string[]>(loadRecent);
    const wrap = useRef<HTMLDivElement>(null);
    const input = useRef<HTMLInputElement>(null);
    // Esc clears the box, then closes the search. Through the shared overlay stack (not the box's
    // own keydown), which runs first and would otherwise hand Esc to an older overlay underneath,
    // such as the Place devices panel.
    useEscapeToClose(() => {
        if (text !== '') {
            setText('');
            setMessage(null);
        } else setOpen(false);
    }, open);
    const list = useRef<HTMLDivElement>(null);
    const marker = useRef<L.Marker | null>(null);

    // The marker belongs to this map; take it away with the component or the map.
    useEffect(
        () => () => {
            marker.current?.remove();
            marker.current = null;
        },
        [map],
    );

    useEffect(() => {
        if (!open) return;
        input.current?.focus();
        input.current?.select();
        const onDown = (e: PointerEvent) => {
            if (wrap.current && !wrap.current.contains(e.target as Node)) setOpen(false);
        };
        document.addEventListener('pointerdown', onDown);
        return () => document.removeEventListener('pointerdown', onDown);
    }, [open]);

    // "/" anywhere on the page (not while typing somewhere) opens the search.
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
            const t = e.target as HTMLElement | null;
            if (t && (t.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName))) return;
            e.preventDefault();
            setOpen(true);
            input.current?.focus();
            input.current?.select();
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, []);

    const query = text.trim();
    const n = query.toLowerCase();
    const coords = query ? parseCoords(query) : null;
    const isCoords = coords !== null && !('error' in coords);
    const lookForDevices = n !== '' && !isCoords;

    const { shown, total, hidden } = useMemo(() => {
        if (!lookForDevices) return { shown: [] as GeoDevice[], total: 0, hidden: 0 };
        const hits = devices.filter((d) => matches(d, n));
        const ids = new Set(hits.map((d) => d.id));
        const hidden = allDevices.filter((d) => !ids.has(d.id) && matches(d, n)).length;
        hits.sort((a, b) => (a.status === 'down' ? 0 : 1) - (b.status === 'down' ? 0 : 1) || displayName(a).localeCompare(displayName(b)));
        return { shown: hits.slice(0, DEVICE_MAX), total: hits.length, hidden };
    }, [devices, allDevices, n, lookForDevices]);

    // Devices with no location: the server searches them (name, IP, vendor, model).
    const debounced = useDebounced(lookForDevices ? query : '');
    const { data: unplacedPage } = useDeviceList(
        { geo: 'unplaced', q: debounced || undefined, per_page: UNPLACED_MAX, fields: 'summary' },
        { enabled: open && debounced !== '' },
    );
    const unplaced = debounced !== '' && debounced === query ? (unplacedPage?.data ?? []) : [];

    const items: Item[] = [
        ...shown.map((device) => ({ kind: 'device' as const, device })),
        ...unplaced.map((device) => ({ kind: 'unplaced' as const, device })),
        ...(query && (isCoords || geocoderEnabled) ? [{ kind: 'place' as const, query }] : []),
    ];
    const active = Math.min(hl, Math.max(0, items.length - 1));
    // Arrow keys move the highlight; keep it in view when it goes past the list's edge.
    useEffect(() => {
        list.current?.querySelector(`[data-k="${active}"]`)?.scrollIntoView({ block: 'nearest' });
    }, [active, query]);

    const remember = (q: string) => {
        const next = [q, ...recent.filter((r) => r !== q)].slice(0, RECENT_MAX);
        setRecent(next);
        try {
            window.localStorage.setItem(RECENT_KEY, JSON.stringify(next));
        } catch {
            /* storage off: recent places last for this visit */
        }
    };

    const show = (lat: number, lng: number, label: string, zoom: number) => {
        if (!map) return;
        marker.current?.remove();
        const m = L.marker([lat, lng], { icon: foundIcon(), title: 'Click to remove', keyboard: false, zIndexOffset: 1000 });
        // The label can be the geocoder's place name: shown as text, never as HTML.
        m.bindTooltip(textLabel(label), { permanent: true, direction: 'right', offset: [10, -18] });
        m.on('click', () => {
            m.remove();
            if (marker.current === m) marker.current = null;
        });
        m.addTo(map);
        marker.current = m;
        map.flyTo([lat, lng], zoom);
    };

    function pickDevice(d: GeoDevice) {
        remember(displayName(d));
        setMessage(null);
        setOpen(false);
        onPickDevice(d.id);
    }

    function pickUnplaced(d: Device) {
        if (onPlaceDevice) {
            setOpen(false);
            onPlaceDevice(d);
        } else setMessage({ text: `${displayName(d)} isn't on the map yet.`, tone: 'err' });
    }

    async function go(q = text) {
        const query = q.trim();
        if (query === '' || geocode.isPending) return;
        const coords = parseCoords(query);
        if (coords && 'error' in coords) {
            setMessage({ text: coords.error, tone: 'err' });
            return;
        }
        if (coords) {
            const label = `${coords.lat.toFixed(5)}, ${coords.lng.toFixed(5)}`;
            show(coords.lat, coords.lng, label, Math.min(COORD_ZOOM, zoomMax));
            remember(query);
            setMessage({ text: `Went to ${label}.`, tone: 'ok' });
            return;
        }
        if (!geocoderEnabled) {
            setMessage({ text: 'No device matches, and address lookup is turned off on this server. Enter coordinates instead, like 30.08, -94.13.', tone: 'err' });
            return;
        }
        setMessage(null);
        let hit = null;
        try {
            hit = await geocode.mutateAsync(query);
        } catch {
            /* treated as no result */
        }
        if (!hit) {
            setMessage({ text: `Nothing found for "${query}". Try adding the city or state.`, tone: 'err' });
            return;
        }
        show(hit.lat, hit.lng, hit.label, Math.min(ADDRESS_ZOOM, zoomMax));
        remember(query);
        setMessage({ text: hit.label, tone: 'ok' });
    }

    function pick(it: Item | undefined) {
        if (!it) return void go();
        if (it.kind === 'device') pickDevice(it.device);
        else if (it.kind === 'unplaced') pickUnplaced(it.device);
        else void go(it.query);
    }

    // A recent pick: a device by that name if it's on the map, otherwise the place it was.
    function pickRecent(r: string) {
        setText(r);
        setHl(0);
        const d = devices.find((x) => displayName(x) === r);
        if (d) pickDevice(d);
        else void go(r);
    }

    const row = (on: boolean) => `flex w-full items-center gap-2.5 rounded-lg px-2 py-1.5 text-left transition-colors ${on ? 'bg-white/[0.08]' : 'hover:bg-white/[0.05]'}`;
    let i = 0;

    return (
        <div ref={wrap} className="relative">
            <button
                type="button"
                onClick={() => setOpen((o) => !o)}
                aria-expanded={open}
                aria-label="Search devices or go to a place"
                title="Search devices or go to a place ( / )"
                className={`grid h-9 w-9 place-items-center rounded-full bg-surface/95 shadow-[0_10px_30px_-10px_rgba(0,0,0,0.9)] ring-1 backdrop-blur-xl transition-colors ${
                    open ? 'text-emerald-300 ring-emerald-400/45' : 'text-white/75 ring-white/15 hover:text-white'
                }`}
            >
                <MagnifyingGlass weight="bold" className="h-[18px] w-[18px]" />
            </button>

            {open && (
                <div className="absolute bottom-[calc(100%+0.6rem)] left-0 w-[23rem] max-w-[calc(100vw-1.5rem)] rounded-2xl bg-surface/95 p-2.5 shadow-[0_30px_80px_-20px_rgba(0,0,0,0.9)] ring-1 ring-white/10 backdrop-blur-xl">
                    <form
                        className="flex gap-1.5"
                        onSubmit={(e) => {
                            e.preventDefault();
                            pick(items[active]);
                        }}
                    >
                        <div className="relative min-w-0 flex-1">
                            <MagnifyingGlass weight="bold" className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-white/40" />
                            <input
                                ref={input}
                                type="search"
                                value={text}
                                onChange={(e) => {
                                    setText(e.target.value);
                                    setHl(0);
                                    setMessage(null);
                                }}
                                onKeyDown={(e) => {
                                    if (e.key === 'ArrowDown') {
                                        e.preventDefault();
                                        setHl(Math.min(items.length - 1, active + 1));
                                    } else if (e.key === 'ArrowUp') {
                                        e.preventDefault();
                                        setHl(Math.max(0, active - 1));
                                    } else if ((e.key === 'PageDown' || e.key === 'PageUp') && items.length > 0) {
                                        // A page is as many rows as the list shows, less one so the
                                        // last row of this page is the first of the next.
                                        e.preventDefault();
                                        const box = list.current;
                                        const rowH = (box?.querySelector('[data-k]') as HTMLElement | null)?.offsetHeight ?? 40;
                                        const page = Math.max(1, Math.floor((box?.clientHeight ?? 0) / rowH) - 1);
                                        setHl(e.key === 'PageDown' ? Math.min(items.length - 1, active + page) : Math.max(0, active - page));
                                    }
                                }}
                                placeholder={geocoderEnabled ? 'Device, address or lat, lon' : 'Device or lat, lon'}
                                aria-label={geocoderEnabled ? 'Device, address or coordinates' : 'Device or coordinates'}
                                autoComplete="off"
                                spellCheck={false}
                                className="w-full rounded-lg bg-white/[0.04] py-2 pl-8 pr-2 text-base text-white ring-1 ring-white/10 outline-none transition placeholder:text-white/30 focus:ring-emerald-400/45 sm:text-[13px] [&::-webkit-search-cancel-button]:hidden"
                            />
                        </div>
                        <button
                            type="submit"
                            disabled={geocode.isPending || query === ''}
                            className="shrink-0 rounded-lg bg-emerald-500 px-3.5 text-[13px] font-semibold text-emerald-950 transition-colors hover:bg-emerald-400 disabled:opacity-50"
                        >
                            {geocode.isPending ? '…' : 'Go'}
                        </button>
                    </form>

                    {query !== '' && (
                        <div ref={list} className="mt-1.5 max-h-72 overflow-y-auto">
                            {(shown.length > 0 || unplaced.length > 0) && (
                                <p className="mx-2 mb-0.5 mt-1.5 text-[11px] text-white/35">Devices{total > 0 && ` · ${total}`}</p>
                            )}
                            {total > shown.length && (
                                <p className="mx-2 mb-1 text-[11.5px] text-amber-300">
                                    Showing {shown.length} of {total}. Keep typing to narrow it down.
                                </p>
                            )}
                            {shown.map((d) => {
                                const k = i++;
                                const name = displayName(d);
                                // With an alias shown, the hostname goes underneath (it may be what matched).
                                const host = d.alias?.trim() ? d.name : null;
                                return (
                                    <button key={`d${d.id}`} data-k={k} type="button" onClick={() => pick(items[k])} onMouseEnter={() => setHl(k)} className={row(k === active)}>
                                        <span className={`h-2 w-2 shrink-0 rounded-full ${STATUS_DOT[d.status] ?? STATUS_DOT.unknown}`} />
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate text-[13px] text-white/90"><Hit text={name} n={n} /></span>
                                            <span className="block truncate font-mono text-[11px] text-white/45">
                                                {host && <><Hit text={host} n={n} /> · </>}
                                                {d.mgmt_ip ? <Hit text={d.mgmt_ip} n={n} /> : 'no address'}
                                            </span>
                                        </span>
                                    </button>
                                );
                            })}
                            {unplaced.map((d) => {
                                const k = i++;
                                return (
                                    <button key={`u${d.id}`} data-k={k} type="button" onClick={() => pick(items[k])} onMouseEnter={() => setHl(k)} className={row(k === active)}>
                                        <span className={`h-2 w-2 shrink-0 rounded-full ${STATUS_DOT[d.status] ?? STATUS_DOT.unknown}`} />
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate text-[13px] text-white/90"><Hit text={displayName(d)} n={n} /></span>
                                            <span className="block truncate font-mono text-[11px] text-white/45">{d.mgmt_ip ?? 'no address'}</span>
                                        </span>
                                        <span className="shrink-0 rounded-full px-2 py-px text-[10.5px] text-white/60 ring-1 ring-white/15">
                                            {onPlaceDevice ? 'Not placed · Place it' : 'Not placed'}
                                        </span>
                                    </button>
                                );
                            })}
                            {hidden > 0 && (
                                <p className="mx-2 mt-1 text-[11.5px] text-amber-300">
                                    {hidden} more device{hidden === 1 ? ' matches' : 's match'}, hidden by the filter.
                                </p>
                            )}
                            {lookForDevices && shown.length === 0 && unplaced.length === 0 && hidden === 0 && (
                                <p className="mx-2 mt-1.5 text-[11.5px] text-white/40">No devices match.</p>
                            )}
                            {items.length > 0 && items[items.length - 1].kind === 'place' && (() => {
                                const k = items.length - 1;
                                return (
                                    <>
                                        {k > 0 && <p className="mx-2 mb-0.5 mt-2 text-[11px] text-white/35">Or</p>}
                                        <button data-k={k} type="button" onClick={() => pick(items[k])} onMouseEnter={() => setHl(k)} className={`${row(k === active)} text-[13px] text-white/80`}>
                                            {isCoords ? `Go to ${query}` : `Look up "${query}" as an address`}
                                        </button>
                                    </>
                                );
                            })()}
                        </div>
                    )}

                    {(geocode.isPending || message) && (
                        <p className={`mx-1 mt-2 text-xs leading-snug ${geocode.isPending ? 'text-white/50' : message?.tone === 'err' ? 'text-rose-300' : 'text-emerald-200'}`}>
                            {geocode.isPending ? 'Looking up…' : message?.text}
                        </p>
                    )}
                    {query === '' && recent.length > 0 && (
                        <>
                            <p className="mx-1 mt-2 text-[11px] text-white/35">Recent</p>
                            <div className="mt-1 flex flex-wrap gap-1.5">
                                {recent.map((r) => (
                                    <button
                                        key={r}
                                        type="button"
                                        title={r}
                                        onClick={() => pickRecent(r)}
                                        className="max-w-full truncate rounded-full px-2.5 py-0.5 text-[11.5px] text-white/60 ring-1 ring-white/10 transition-colors hover:bg-white/5 hover:text-white/90"
                                    >
                                        {r}
                                    </button>
                                ))}
                            </div>
                        </>
                    )}
                    {query === '' && (
                        <p className="mx-1 mt-2 text-[11px] leading-relaxed text-white/35">
                            A device name, alias or IP, {geocoderEnabled ? 'an address, ' : ''}or coordinates like 29.7604, -95.3698 or 29°45'37"N
                            95°22'11"W. A pasted map link works too. Press / to open this.
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}
