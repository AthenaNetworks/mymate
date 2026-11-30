import { useEffect, useRef, useState } from 'react';
import L from 'leaflet';
import { Crosshair, MagnifyingGlass } from '@phosphor-icons/react';
import { useGeocode } from '../api/geo';
import { parseCoords } from '../lib/parseCoords';

const RECENT_KEY = 'mymate.geo.gotoRecent';
const RECENT_MAX = 4;
/** Zoom for coordinates (about street level) and for an address (the placing box's level). */
const COORD_ZOOM = 16;
const ADDRESS_ZOOM = 14;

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

/**
 * "Go to" on the Geo map (bottom left): an address, or a latitude/longitude, and the map flies
 * there and drops a marker. Coordinates are read in the browser (see parseCoords) and never
 * leave it; an address goes through the server's geocoder, which may be switched off
 * (MYMATE_MAP_GEOCODER_URL empty), in which case only coordinates are offered. Clicking the
 * marker removes it. The last few places are remembered in this browser.
 */
export function GoToLocation({ map, geocoderEnabled }: { map: L.Map | null; geocoderEnabled: boolean }) {
    const geocode = useGeocode();
    const [open, setOpen] = useState(false);
    const [text, setText] = useState('');
    const [message, setMessage] = useState<{ text: string; tone: 'ok' | 'err' } | null>(null);
    const [recent, setRecent] = useState<string[]>(loadRecent);
    const wrap = useRef<HTMLDivElement>(null);
    const input = useRef<HTMLInputElement>(null);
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
        m.bindTooltip(label, { permanent: true, direction: 'right', offset: [10, -18] });
        m.on('click', () => {
            m.remove();
            if (marker.current === m) marker.current = null;
        });
        m.addTo(map);
        marker.current = m;
        map.flyTo([lat, lng], zoom);
    };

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
            show(coords.lat, coords.lng, label, COORD_ZOOM);
            remember(query);
            setMessage({ text: `Went to ${label}.`, tone: 'ok' });
            return;
        }
        if (!geocoderEnabled) {
            setMessage({ text: 'Address lookup is turned off on this server. Enter coordinates instead, like 30.08, -94.13.', tone: 'err' });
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
        show(hit.lat, hit.lng, hit.label, ADDRESS_ZOOM);
        remember(query);
        setMessage({ text: hit.label, tone: 'ok' });
    }

    return (
        <div ref={wrap} className="relative">
            <button
                type="button"
                onClick={() => setOpen((o) => !o)}
                aria-expanded={open}
                aria-label="Go to a place"
                title="Go to a place"
                className={`grid h-9 w-9 place-items-center rounded-full bg-surface/95 shadow-[0_10px_30px_-10px_rgba(0,0,0,0.9)] ring-1 backdrop-blur-xl transition-colors ${
                    open ? 'text-emerald-300 ring-emerald-400/45' : 'text-white/75 ring-white/15 hover:text-white'
                }`}
            >
                <Crosshair weight="bold" className="h-[18px] w-[18px]" />
            </button>

            {open && (
                <div className="absolute bottom-[calc(100%+0.6rem)] left-0 w-[21rem] max-w-[calc(100vw-1.5rem)] rounded-2xl bg-surface/95 p-2.5 shadow-[0_30px_80px_-20px_rgba(0,0,0,0.9)] ring-1 ring-white/10 backdrop-blur-xl">
                    <form
                        className="flex gap-1.5"
                        onSubmit={(e) => {
                            e.preventDefault();
                            void go();
                        }}
                    >
                        <div className="relative min-w-0 flex-1">
                            <MagnifyingGlass weight="bold" className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-white/40" />
                            <input
                                ref={input}
                                type="search"
                                value={text}
                                onChange={(e) => setText(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Escape') {
                                        e.preventDefault();
                                        if (text !== '') {
                                            setText('');
                                            setMessage(null);
                                        } else setOpen(false);
                                    }
                                }}
                                placeholder={geocoderEnabled ? 'Address or lat, lon' : 'Latitude, longitude'}
                                aria-label={geocoderEnabled ? 'Address or coordinates' : 'Coordinates'}
                                autoComplete="off"
                                spellCheck={false}
                                className="w-full rounded-lg bg-white/[0.04] py-2 pl-8 pr-2 text-base text-white ring-1 ring-white/10 outline-none transition placeholder:text-white/30 focus:ring-emerald-400/45 sm:text-[13px] [&::-webkit-search-cancel-button]:hidden"
                            />
                        </div>
                        <button
                            type="submit"
                            disabled={geocode.isPending || text.trim() === ''}
                            className="shrink-0 rounded-lg bg-emerald-500 px-3.5 text-[13px] font-semibold text-emerald-950 transition-colors hover:bg-emerald-400 disabled:opacity-50"
                        >
                            {geocode.isPending ? '…' : 'Go'}
                        </button>
                    </form>
                    {(geocode.isPending || message) && (
                        <p className={`mx-1 mt-2 text-xs leading-snug ${geocode.isPending ? 'text-white/50' : message?.tone === 'err' ? 'text-rose-300' : 'text-emerald-200'}`}>
                            {geocode.isPending ? 'Looking up…' : message?.text}
                        </p>
                    )}
                    {recent.length > 0 && (
                        <>
                            <p className="mx-1 mt-2 text-[11px] text-white/35">Recent</p>
                            <div className="mt-1 flex flex-wrap gap-1.5">
                                {recent.map((r) => (
                                    <button
                                        key={r}
                                        type="button"
                                        title={r}
                                        onClick={() => {
                                            setText(r);
                                            void go(r);
                                        }}
                                        className="max-w-full truncate rounded-full px-2.5 py-0.5 text-[11.5px] text-white/60 ring-1 ring-white/10 transition-colors hover:bg-white/5 hover:text-white/90"
                                    >
                                        {r}
                                    </button>
                                ))}
                            </div>
                        </>
                    )}
                    <p className="mx-1 mt-2 text-[11px] leading-relaxed text-white/35">
                        {geocoderEnabled ? 'An address, or coordinates' : 'Coordinates'} like 29.7604, -95.3698 or 29°45'37"N 95°22'11"W. A pasted map
                        link works too. Click the marker to remove it.
                    </p>
                </div>
            )}
        </div>
    );
}
