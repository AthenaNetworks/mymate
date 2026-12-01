import { useEffect, useMemo, useRef, useState } from 'react';
import { AppWindow, ArrowSquareOut, CaretDown, CaretRight, ClipboardText, MapTrifold, NavigationArrow, X } from '@phosphor-icons/react';
import { useDeviceSummary } from '../../device-page/api/devicePage';
import { openDevicePage, showOnMap } from '../../device-page/lib/location';
import { useMaps } from '../../maps/api/maps';
import { copyText } from '../../../lib/copyText';
import { relativeTime } from '../../../lib/relativeTime';
import { pushToast } from '../../../lib/toast';
import type { NetworkMap } from '../../../types';
import type { GeoDevice } from '../api/sites';

/**
 * Where the device menu opened: the pin's device, the point in the Geo view it opened at (px from
 * the view's top-left), the view's size (to keep the menu on screen), and whether it's the phone
 * sheet (a long press) rather than the desktop menu (a right-click).
 */
export interface GeoMenuTarget {
    device: GeoDevice;
    x: number;
    y: number;
    width: number;
    height: number;
    sheet: boolean;
}

// Sized from real map names: most are 25-35 characters (sub-maps with their parent in front run
// to ~50), so the one-map row shows about 26 characters beside "Show on map" and the submenu
// about 45 before truncating. The full name is always in the tooltip.
const MENU_W = 320;
const SUB_W = 320;
const MENU_H = 204; // header + four rows; used to flip the menu up near the bottom edge

/** Turn-by-turn directions to a point in Google Maps (the maps app on a phone, if installed). */
export function directionsUrl(lat: number, lng: number): string {
    return `https://www.google.com/maps/dir/?api=1&destination=${lat},${lng}`;
}

const STATUS_DOT: Record<GeoDevice['status'], string> = { up: 'bg-emerald-400', down: 'bg-rose-500', unknown: 'bg-zinc-500' };

function statusText(d: GeoDevice): string {
    if (d.status === 'down') return d.down_since ? `Down, ${relativeTime(d.down_since).replace(' ago', '')}` : 'Down';
    return d.status === 'up' ? 'Up' : 'Status unknown';
}

/** "Parent › Child" for a sub-map, so two maps with the same name can be told apart. */
function mapParents(map: { id: number }, byId: Map<number, NetworkMap>): string {
    const names: string[] = [];
    let parent = byId.get(map.id)?.parent_map_id ?? null;
    for (let guard = 0; parent !== null && guard < 8; guard++) {
        const p = byId.get(parent);
        if (!p) break;
        names.unshift(p.name);
        parent = p.parent_map_id;
    }
    return names.length ? `${names.join(' › ')} › ` : '';
}

/**
 * A device's menu on the Geo page: open its device page, show it on any map it's placed on, or
 * get directions to it. A right-click opens it as a small menu at the pointer (desktop); a long
 * press opens it as a sheet along the bottom (phone). The maps load when the menu opens, from the
 * same summary the device page uses.
 */
export function GeoDeviceMenu({ target, onClose }: { target: GeoMenuTarget; onClose: () => void }) {
    const { device } = target;
    const { data: summary, isLoading } = useDeviceSummary(device.id);
    const { data: allMaps } = useMaps();
    const byId = useMemo(() => new Map((allMaps ?? []).map((m) => [m.id, m])), [allMaps]);
    const maps = useMemo(
        () => (summary?.maps ?? []).map((m) => ({ ...m, parents: mapParents(m, byId) })),
        [summary, byId],
    );
    const [mapsOpen, setMapsOpen] = useState(false);
    const firstItem = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        firstItem.current?.focus({ preventScroll: true });
        const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose(); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);

    const openPage = () => { onClose(); openDevicePage(device.id); };
    const goToMap = (mapId: number) => { onClose(); showOnMap(device.id, mapId); };
    const directions = () => { onClose(); window.open(directionsUrl(device.lat, device.lng), '_blank', 'noopener'); };
    const ip = summary?.mgmt_ip ?? null;
    const copyIp = async () => {
        if (!ip) return;
        onClose();
        // If the browser refuses, show the address so it can be copied by hand.
        pushToast((await copyText(ip)) ? { title: `Copied ${ip}`, tone: 'info' } : { title: "Couldn't copy the address", detail: ip, tone: 'down' });
    };

    // Name and status; `big` is the phone sheet's larger type.
    const header = (big: boolean) => (
        <div className="min-w-0 flex-1">
            <div className="flex items-center gap-2">
                <span className={`h-2 w-2 shrink-0 rounded-full ${STATUS_DOT[device.status]}`} />
                <span className={`truncate font-semibold text-white ${big ? 'text-base' : 'text-[13px]'}`}>{device.name}</span>
            </div>
            <div className={`pl-4 text-white/50 ${big ? 'text-xs' : 'text-[11px]'}`}>{statusText(device)}</div>
        </div>
    );

    if (target.sheet) {
        const row = 'flex h-12 w-full items-center gap-3.5 rounded-lg px-2 text-left text-[15px] text-white/90 active:bg-white/[0.06] disabled:text-white/40';
        return (
            <div className="absolute inset-0 z-[1100]">
                <button aria-label="Close menu" tabIndex={-1} className="absolute inset-0 bg-black/50" onClick={onClose} />
                <section role="dialog" aria-label={device.name} className="absolute inset-x-0 bottom-0 max-h-[85%] overflow-y-auto rounded-t-2xl bg-surface px-3 pb-5 pt-2 shadow-[0_-20px_50px_-15px_rgba(0,0,0,0.9)] ring-1 ring-white/10">
                    <div className="mx-auto mb-2.5 h-1 w-10 rounded-full bg-white/20" />
                    <div className="flex items-center gap-2.5 border-b border-white/[0.08] px-1 pb-3">
                        {header(true)}
                        <button onClick={onClose} aria-label="Close" className="grid h-11 w-11 place-items-center rounded-full text-white/55 active:bg-white/5">
                            <X weight="bold" className="h-4 w-4" />
                        </button>
                    </div>
                    <div className="pt-1.5">
                        <button ref={firstItem} onClick={openPage} className={row}>
                            <AppWindow className="h-5 w-5 shrink-0 text-white/60" /> <span className="flex-1">Open device page</span>
                        </button>
                        {isLoading ? (
                            <button disabled className={row}><MapTrifold className="h-5 w-5 shrink-0 text-white/30" /> <span className="flex-1">Show on map</span><span className="text-xs">Loading...</span></button>
                        ) : maps.length === 0 ? (
                            <button disabled className={row}><MapTrifold className="h-5 w-5 shrink-0 text-white/30" /> <span className="flex-1">Not on any map</span></button>
                        ) : maps.length === 1 ? (
                            <button onClick={() => goToMap(maps[0].id)} className={row}>
                                <MapTrifold className="h-5 w-5 shrink-0 text-white/60" /> <span className="flex-1">Show on map</span>
                                <span className="max-w-[45%] truncate text-xs text-white/50">{maps[0].parents}{maps[0].name}</span>
                            </button>
                        ) : (
                            <>
                                <button onClick={() => setMapsOpen((o) => !o)} aria-expanded={mapsOpen} className={row}>
                                    <MapTrifold className="h-5 w-5 shrink-0 text-white/60" /> <span className="flex-1">Show on map</span>
                                    <span className="font-mono text-xs text-white/45">{maps.length}</span>
                                    <CaretDown weight="bold" className={`h-3.5 w-3.5 text-white/50 transition-transform ${mapsOpen ? 'rotate-180' : ''}`} />
                                </button>
                                {mapsOpen && (
                                    <ul className="mb-1 ml-10 space-y-1">
                                        {maps.map((m) => (
                                            <li key={m.id}>
                                                <button onClick={() => goToMap(m.id)} className="flex h-11 w-full items-center gap-2.5 rounded-lg bg-white/[0.03] px-3 text-left text-sm text-white/85 active:bg-white/[0.07]">
                                                    <MapTrifold weight="bold" className="h-3.5 w-3.5 shrink-0 text-emerald-300" />
                                                    <span className="min-w-0 flex-1 truncate"><span className="text-white/50">{m.parents}</span>{m.name}</span>
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </>
                        )}
                        <div className="mx-2 my-1 h-px bg-white/[0.08]" />
                        <button onClick={copyIp} disabled={!ip} className={row}>
                            <ClipboardText className={`h-5 w-5 shrink-0 ${ip ? 'text-white/60' : 'text-white/30'}`} />
                            <span className="flex-1">{isLoading || ip ? 'Copy management address' : 'No management address'}</span>
                            {isLoading ? <span className="text-xs">Loading...</span> : ip && <span className="max-w-[40%] truncate font-mono text-xs text-white/45">{ip}</span>}
                        </button>
                        <button onClick={directions} className={row}>
                            <NavigationArrow className="h-5 w-5 shrink-0 text-white/60" /> <span className="flex-1">Directions</span>
                            <span className="text-xs text-white/45">opens your maps app</span>
                        </button>
                    </div>
                </section>
            </div>
        );
    }

    // Desktop: at the pointer, flipped left / up when it would run off the view; the maps submenu
    // opens on whichever side has room.
    const left = target.x + MENU_W > target.width - 8 ? Math.max(8, target.x - MENU_W) : target.x;
    const top = target.y + MENU_H > target.height - 8 ? Math.max(8, target.height - 8 - MENU_H) : target.y;
    const subLeft = left + MENU_W + 4 + SUB_W > target.width - 8;
    const item = 'flex h-[34px] w-full items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 text-left text-[13px] text-white/85 hover:bg-white/[0.06] focus-visible:bg-white/[0.06] focus-visible:outline-none disabled:text-white/40 disabled:hover:bg-transparent';

    return (
        <div className="absolute inset-0 z-[1100]" onMouseDown={(e) => { if (e.target === e.currentTarget) onClose(); }} onContextMenu={(e) => { if (e.target === e.currentTarget) { e.preventDefault(); onClose(); } }}>
            <div
                role="menu"
                aria-label={device.name}
                className="absolute w-[320px] rounded-xl bg-surface/95 text-xs shadow-[0_20px_50px_-15px_rgba(0,0,0,0.9)] ring-1 ring-white/10 backdrop-blur-xl"
                style={{ left, top }}
                onContextMenu={(e) => e.preventDefault()}
            >
                <div className="flex border-b border-white/[0.08] px-3 py-2.5">{header(false)}</div>
                <div className="p-1">
                    <button ref={firstItem} role="menuitem" onClick={openPage} onMouseEnter={() => setMapsOpen(false)} className={item}>
                        <AppWindow className="h-4 w-4 shrink-0 text-white/60" /> <span className="flex-1">Open device page</span>
                    </button>
                    <div className="relative">
                        {isLoading ? (
                            <button role="menuitem" disabled className={item}><MapTrifold className="h-4 w-4 shrink-0 text-white/30" /> <span className="flex-1">Show on map</span><span className="text-[11px]">Loading...</span></button>
                        ) : maps.length === 0 ? (
                            <button role="menuitem" disabled className={item}><MapTrifold className="h-4 w-4 shrink-0 text-white/30" /> <span className="flex-1">Not on any map</span></button>
                        ) : maps.length === 1 ? (
                            <button role="menuitem" onClick={() => goToMap(maps[0].id)} onMouseEnter={() => setMapsOpen(false)} title={`${maps[0].parents}${maps[0].name}`} className={item}>
                                <MapTrifold className="h-4 w-4 shrink-0 text-white/60" /> <span className="shrink-0">Show on map</span>
                                <span className="min-w-0 flex-1 truncate text-right text-xs text-white/50">{maps[0].parents}{maps[0].name}</span>
                            </button>
                        ) : (
                            <button
                                role="menuitem"
                                aria-haspopup="menu"
                                aria-expanded={mapsOpen}
                                onClick={() => setMapsOpen((o) => !o)}
                                onMouseEnter={() => setMapsOpen(true)}
                                onKeyDown={(e) => { if (e.key === 'ArrowRight') setMapsOpen(true); }}
                                className={`${item} ${mapsOpen ? 'bg-white/[0.06]' : ''}`}
                            >
                                <MapTrifold className="h-4 w-4 shrink-0 text-white/60" /> <span className="flex-1">Show on map</span>
                                <span className="font-mono text-[11px] text-white/45">{maps.length}</span>
                                <CaretRight weight="bold" className="h-3 w-3 text-white/50" />
                            </button>
                        )}
                        {mapsOpen && maps.length > 1 && (
                            <div
                                role="menu"
                                aria-label="Show on map"
                                className={`absolute top-[-4px] max-h-80 w-[320px] overflow-y-auto rounded-xl bg-surface/95 p-1 shadow-[0_20px_50px_-15px_rgba(0,0,0,0.9)] ring-1 ring-white/10 backdrop-blur-xl ${subLeft ? 'right-full mr-2' : 'left-full ml-2'}`}
                            >
                                {maps.map((m) => (
                                    <button key={m.id} role="menuitem" onClick={() => goToMap(m.id)} title={`${m.parents}${m.name}`} className={item}>
                                        <MapTrifold weight="bold" className="h-3.5 w-3.5 shrink-0 text-emerald-300" />
                                        <span className="min-w-0 flex-1 truncate"><span className="text-white/50">{m.parents}</span>{m.name}</span>
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>
                    <div className="mx-1.5 my-1 h-px bg-white/[0.08]" />
                    <button role="menuitem" onClick={copyIp} disabled={!ip} onMouseEnter={() => setMapsOpen(false)} title={ip ?? undefined} className={item}>
                        <ClipboardText className={`h-4 w-4 shrink-0 ${ip ? 'text-white/60' : 'text-white/30'}`} />
                        <span className="shrink-0">{isLoading || ip ? 'Copy management address' : 'No management address'}</span>
                        {isLoading ? <span className="flex-1 text-right text-[11px]">Loading...</span> : ip && <span className="min-w-0 flex-1 truncate text-right font-mono text-[11px] text-white/45">{ip}</span>}
                    </button>
                    <button role="menuitem" onClick={directions} onMouseEnter={() => setMapsOpen(false)} className={item}>
                        <NavigationArrow className="h-4 w-4 shrink-0 text-white/60" /> <span className="flex-1">Directions</span>
                        <ArrowSquareOut className="h-3.5 w-3.5 text-white/40" />
                    </button>
                </div>
            </div>
        </div>
    );
}
