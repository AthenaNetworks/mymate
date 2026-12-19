import { useEffect, useMemo, useRef, useState, type CSSProperties, type ReactNode } from 'react';
import { pausedSince } from '../../../lib/paused';
import { StatusDot } from '../../../components/StatusDot';
import { AppWindow, ArrowSquareOut, ArrowsOutCardinal, CaretDown, CaretRight, ClipboardText, MapPin, MapTrifold, X } from '@phosphor-icons/react';
import { useDeviceSummary } from '../../device-page/api/devicePage';
import { openDevicePage, showOnMap } from '../../device-page/lib/location';
import { useMaps } from '../../maps/api/maps';
import { copyText } from '../../../lib/copyText';
import { displayName } from '../../../lib/deviceName';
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
export const MENU_W = 320;
const SUB_W = 320;
export const MENU_H = 204; // header + four rows; used to keep the menu inside the view
/** An admin's menu has a fifth row, Move pin. */
export const menuHeight = (canMove: boolean) => MENU_H + (canMove ? 34 : 0);

/** Admins: move a placed device's pin (the explicit way on a touch screen, where pins don't drag). */
export type OnMovePin = (device: GeoDevice) => void;

/**
 * A pin at a point in Google Maps: the maps app on a phone, if installed, or the website. From
 * there the user can ask for directions themselves.
 */
export function externalMapsUrl(lat: number, lng: number): string {
    return `https://www.google.com/maps/search/?api=1&query=${lat},${lng}`;
}

export const STATUS_DOT: Record<GeoDevice['status'], string> = { up: 'bg-emerald-400', down: 'bg-rose-500', unknown: 'bg-zinc-500' };

/** A device's state for grouping and counting: paused (status frozen) apart from up, down and unknown. */
export type GeoState = GeoDevice['status'] | 'paused';
export const geoState = (d: GeoDevice): GeoState => (d.paused ? 'paused' : d.status);

/** The small status dot in the geo menus; a paused device gets the struck-through dot. */
export function GeoDot({ d, big = false }: { d: GeoDevice; big?: boolean }) {
    if (d.paused) return <StatusDot status={d.status} paused pausedAt={d.paused_at} className={big ? '' : 'h-2 w-2'} />;
    return <span className={`${big ? 'h-2.5 w-2.5' : 'h-2 w-2'} shrink-0 rounded-full ${STATUS_DOT[d.status]}`} />;
}

/** How long a down device has been down, short: "14m", "2h". Null when not down or unknown. */
export function downFor(d: GeoDevice): string | null {
    return !d.paused && d.status === 'down' && d.down_since ? relativeTime(d.down_since).replace(' ago', '') : null;
}

function statusText(d: GeoDevice): string {
    if (d.paused) {
        const since = pausedSince(d.paused_at);
        return `Paused${since ? ` since ${since}` : ''}, last seen ${d.status}`;
    }
    if (d.status === 'down') return d.down_since ? `Down, ${downFor(d)}` : 'Down';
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
 * What the device menu offers, shared by the pin menu and the cluster list: the maps the device is
 * on (loaded when the menu opens, from the same summary the device page uses) and the actions.
 * Every action closes the menu first.
 */
function useDeviceActions(device: GeoDevice, onClose: () => void, onMove?: OnMovePin) {
    const { data: summary, isLoading } = useDeviceSummary(device.id);
    const { data: allMaps } = useMaps();
    const byId = useMemo(() => new Map((allMaps ?? []).map((m) => [m.id, m])), [allMaps]);
    const maps = useMemo(
        () => (summary?.maps ?? []).map((m) => ({ ...m, parents: mapParents(m, byId) })),
        [summary, byId],
    );
    const ip = device.mgmt_ip;

    return {
        maps,
        isLoading,
        ip,
        openPage: () => { onClose(); openDevicePage(device.id); },
        goToMap: (mapId: number) => { onClose(); showOnMap(device.id, mapId); },
        viewExternal: () => { onClose(); window.open(externalMapsUrl(device.lat, device.lng), '_blank', 'noopener'); },
        move: onMove ? () => { onClose(); onMove(device); } : null,
        copyIp: async () => {
            if (!ip) return;
            onClose();
            // If the browser refuses, show the address so it can be copied by hand.
            pushToast((await copyText(ip)) ? { title: `Copied ${ip}`, tone: 'info' } : { title: "Couldn't copy the address", detail: ip, tone: 'down' });
        },
    };
}

/** Name and status; `big` is the phone sheet's larger type. */
function DeviceHeader({ device, big }: { device: GeoDevice; big: boolean }) {
    return (
        <div className="min-w-0 flex-1">
            <div className="flex items-center gap-2">
                <GeoDot d={device} />
                <span className={`truncate font-semibold text-white ${big ? 'text-base' : 'text-[13px]'}`}>{displayName(device)}</span>
            </div>
            <div className={`pl-4 text-white/50 ${big ? 'text-xs' : 'text-[11px]'}`}>{statusText(device)}</div>
        </div>
    );
}

/** Desktop menu panel chrome, shared with the cluster list. */
export const PANEL = 'absolute w-[320px] rounded-xl bg-surface/95 text-xs shadow-[0_20px_50px_-15px_rgba(0,0,0,0.9)] ring-1 ring-white/10 backdrop-blur-xl';
export const ITEM = 'flex h-[34px] w-full items-center gap-2.5 whitespace-nowrap rounded-lg px-2.5 text-left text-[13px] text-white/85 hover:bg-white/[0.06] focus-visible:bg-white/[0.06] focus-visible:outline-none disabled:text-white/40 disabled:hover:bg-transparent';

/**
 * The desktop device menu: a panel the caller positions with `style`. `left` is where it sits in
 * the view (px) and `viewWidth` the view's width, so the maps submenu opens on whichever side has
 * room. `focus` puts the keyboard on its first item (off when it opens beside the cluster list).
 */
export function DevicePanel({ device, onClose, onMove, style, left, viewWidth, focus = true }: {
    device: GeoDevice;
    onClose: () => void;
    onMove?: OnMovePin;
    style: CSSProperties;
    left: number;
    viewWidth: number;
    focus?: boolean;
}) {
    const a = useDeviceActions(device, onClose, onMove);
    const [mapsOpen, setMapsOpen] = useState(false);
    const firstItem = useRef<HTMLButtonElement>(null);
    useEffect(() => setMapsOpen(false), [device.id]);
    useEffect(() => { if (focus) firstItem.current?.focus({ preventScroll: true }); }, [focus]);
    const subLeft = left + MENU_W + 4 + SUB_W > viewWidth - 8;
    const { maps } = a;

    return (
        <div role="menu" aria-label={displayName(device)} className={PANEL} style={style} onContextMenu={(e) => e.preventDefault()}>
            <div className="flex border-b border-white/[0.08] px-3 py-2.5"><DeviceHeader device={device} big={false} /></div>
            <div className="p-1">
                <button ref={firstItem} role="menuitem" onClick={a.openPage} onMouseEnter={() => setMapsOpen(false)} className={ITEM}>
                    <AppWindow className="h-4 w-4 shrink-0 text-white/60" /> <span className="flex-1">Open device page</span>
                </button>
                <div className="relative">
                    {a.isLoading ? (
                        <button role="menuitem" disabled className={ITEM}><MapTrifold className="h-4 w-4 shrink-0 text-white/30" /> <span className="flex-1">Show on map</span><span className="text-[11px]">Loading...</span></button>
                    ) : maps.length === 0 ? (
                        <button role="menuitem" disabled className={ITEM}><MapTrifold className="h-4 w-4 shrink-0 text-white/30" /> <span className="flex-1">Not on any map</span></button>
                    ) : maps.length === 1 ? (
                        <button role="menuitem" onClick={() => a.goToMap(maps[0].id)} onMouseEnter={() => setMapsOpen(false)} title={`${maps[0].parents}${maps[0].name}`} className={ITEM}>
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
                            className={`${ITEM} ${mapsOpen ? 'bg-white/[0.06]' : ''}`}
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
                                <button key={m.id} role="menuitem" onClick={() => a.goToMap(m.id)} title={`${m.parents}${m.name}`} className={ITEM}>
                                    <MapTrifold weight="bold" className="h-3.5 w-3.5 shrink-0 text-emerald-300" />
                                    <span className="min-w-0 flex-1 truncate"><span className="text-white/50">{m.parents}</span>{m.name}</span>
                                </button>
                            ))}
                        </div>
                    )}
                </div>
                <div className="mx-1.5 my-1 h-px bg-white/[0.08]" />
                <button role="menuitem" onClick={a.copyIp} disabled={!a.ip} onMouseEnter={() => setMapsOpen(false)} title={a.ip ?? undefined} className={ITEM}>
                    <ClipboardText className={`h-4 w-4 shrink-0 ${a.ip ? 'text-white/60' : 'text-white/30'}`} />
                    <span className="shrink-0">{a.ip ? 'Copy management address' : 'No management address'}</span>
                    {a.ip && <span className="min-w-0 flex-1 truncate text-right font-mono text-[11px] text-white/45">{a.ip}</span>}
                </button>
                <button role="menuitem" onClick={a.viewExternal} onMouseEnter={() => setMapsOpen(false)} className={ITEM}>
                    <MapPin className="h-4 w-4 shrink-0 text-white/60" /> <span className="flex-1">View on external Maps</span>
                    <ArrowSquareOut className="h-3.5 w-3.5 text-white/40" />
                </button>
                {a.move && (
                    <button role="menuitem" onClick={a.move} onMouseEnter={() => setMapsOpen(false)} className={ITEM}>
                        <ArrowsOutCardinal className="h-4 w-4 shrink-0 text-white/60" /> <span className="flex-1">Move pin</span>
                    </button>
                )}
            </div>
        </div>
    );
}

/** Phone sheet chrome, shared with the cluster list. */
export function Sheet({ label, onClose, children }: { label: string; onClose: () => void; children: ReactNode }) {
    return (
        <div className="absolute inset-0 z-30">
            <button aria-label="Close menu" tabIndex={-1} className="absolute inset-0 bg-black/50" onClick={onClose} />
            <section role="dialog" aria-label={label} className="absolute inset-x-0 bottom-0 flex max-h-[85%] flex-col rounded-t-2xl bg-surface px-3 pb-5 pt-2 shadow-[0_-20px_50px_-15px_rgba(0,0,0,0.9)] ring-1 ring-white/10">
                <div className="mx-auto mb-2.5 h-1 w-10 shrink-0 rounded-full bg-white/20" />
                {children}
            </section>
        </div>
    );
}

export function CloseButton({ onClose }: { onClose: () => void }) {
    return (
        <button onClick={onClose} aria-label="Close" className="grid h-11 w-11 shrink-0 place-items-center rounded-full text-white/55 active:bg-white/5">
            <X weight="bold" className="h-4 w-4" />
        </button>
    );
}

/** The phone device menu: its header and items, for inside a {@link Sheet}. */
export function DeviceSheetBody({ device, onClose, onMove }: { device: GeoDevice; onClose: () => void; onMove?: OnMovePin }) {
    const a = useDeviceActions(device, onClose, onMove);
    const [mapsOpen, setMapsOpen] = useState(false);
    const firstItem = useRef<HTMLButtonElement>(null);
    useEffect(() => { firstItem.current?.focus({ preventScroll: true }); }, [device.id]);
    const { maps } = a;
    const row = 'flex h-12 w-full items-center gap-3.5 rounded-lg px-2 text-left text-[15px] text-white/90 active:bg-white/[0.06] disabled:text-white/40';

    return (
        <>
            <div className="flex shrink-0 items-center gap-2.5 border-b border-white/[0.08] px-1 pb-3">
                <DeviceHeader device={device} big />
                <CloseButton onClose={onClose} />
            </div>
            <div className="overflow-y-auto pt-1.5">
                <button ref={firstItem} onClick={a.openPage} className={row}>
                    <AppWindow className="h-5 w-5 shrink-0 text-white/60" /> <span className="flex-1">Open device page</span>
                </button>
                {a.isLoading ? (
                    <button disabled className={row}><MapTrifold className="h-5 w-5 shrink-0 text-white/30" /> <span className="flex-1">Show on map</span><span className="text-xs">Loading...</span></button>
                ) : maps.length === 0 ? (
                    <button disabled className={row}><MapTrifold className="h-5 w-5 shrink-0 text-white/30" /> <span className="flex-1">Not on any map</span></button>
                ) : maps.length === 1 ? (
                    <button onClick={() => a.goToMap(maps[0].id)} className={row}>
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
                                        <button onClick={() => a.goToMap(m.id)} className="flex h-11 w-full items-center gap-2.5 rounded-lg bg-white/[0.03] px-3 text-left text-sm text-white/85 active:bg-white/[0.07]">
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
                <button onClick={a.copyIp} disabled={!a.ip} className={row}>
                    <ClipboardText className={`h-5 w-5 shrink-0 ${a.ip ? 'text-white/60' : 'text-white/30'}`} />
                    <span className="flex-1">{a.ip ? 'Copy management address' : 'No management address'}</span>
                    {a.ip && <span className="max-w-[40%] truncate font-mono text-xs text-white/45">{a.ip}</span>}
                </button>
                <button onClick={a.viewExternal} className={row}>
                    <MapPin className="h-5 w-5 shrink-0 text-white/60" /> <span className="flex-1">View on external Maps</span>
                    <span className="text-xs text-white/45">opens your maps app</span>
                </button>
                {/* Pins don't drag on a touch screen (a finger on one would move it by accident):
                    this is how an admin moves one there. */}
                {a.move && (
                    <button onClick={a.move} className={row}>
                        <ArrowsOutCardinal className="h-5 w-5 shrink-0 text-white/60" /> <span className="flex-1">Move pin</span>
                        <span className="text-xs text-white/45">then tap the new spot</span>
                    </button>
                )}
            </div>
        </>
    );
}

/** Close on Esc while a menu is open. */
export function useEscape(onClose: () => void) {
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose(); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);
}

/** Desktop backdrop: a click or right-click outside the menu closes it. */
export function Backdrop({ onClose, children }: { onClose: () => void; children: ReactNode }) {
    return (
        <div
            className="absolute inset-0 z-30"
            onMouseDown={(e) => { if (e.target === e.currentTarget) onClose(); }}
            onContextMenu={(e) => { if (e.target === e.currentTarget) { e.preventDefault(); onClose(); } }}
        >
            {children}
        </div>
    );
}

/**
 * A device's menu on the Geo page: open its device page, show it on any map it's placed on, copy
 * its management address, view it on external maps, or (admins) move its pin. A right-click opens it as a small menu at the
 * pointer (desktop); a long press opens it as a sheet along the bottom (phone).
 */
export function GeoDeviceMenu({ target, onClose, onMove }: { target: GeoMenuTarget; onClose: () => void; onMove?: OnMovePin }) {
    const { device } = target;
    useEscape(onClose);

    if (target.sheet) {
        return (
            <Sheet label={displayName(device)} onClose={onClose}>
                <DeviceSheetBody device={device} onClose={onClose} onMove={onMove} />
            </Sheet>
        );
    }

    // At the pointer, flipped left / up when it would run off the view.
    const h = menuHeight(!!onMove);
    const left = target.x + MENU_W > target.width - 8 ? Math.max(8, target.x - MENU_W) : target.x;
    const top = target.y + h > target.height - 8 ? Math.max(8, target.height - 8 - h) : target.y;
    return (
        <Backdrop onClose={onClose}>
            <DevicePanel device={device} onClose={onClose} onMove={onMove} style={{ left, top }} left={left} viewWidth={target.width} />
        </Backdrop>
    );
}
