import { useEffect, useMemo, useRef, useState } from 'react';
import { ArrowsDownUp, CaretLeft, CaretRight, MagnifyingGlass } from '@phosphor-icons/react';
import { Backdrop, CloseButton, DevicePanel, DeviceSheetBody, MENU_W, PANEL, Sheet, GeoDot, geoState, type GeoState, downFor, menuHeight, useEscape, type OnMovePin } from './GeoDeviceMenu';
import { displayName } from '../../../lib/deviceName';
import type { GeoDevice } from '../api/sites';

/**
 * Where a cluster's menu opened: the devices in the cluster, the point in the Geo view (px from
 * its top-left), the view's size, and whether it's the phone sheet (a long press) rather than the
 * desktop menu (a right-click).
 */
export interface GeoClusterTarget {
    devices: GeoDevice[];
    x: number;
    y: number;
    width: number;
    height: number;
    sheet: boolean;
}

type Sort = 'name' | 'address';

// Name or address order, remembered per browser like the Geo page's layer toggles.
const SORT_KEY = 'mymate.geo.clusterSort';
function loadSort(): Sort {
    try {
        return localStorage.getItem(SORT_KEY) === 'address' ? 'address' : 'name';
    } catch {
        return 'name';
    }
}
function saveSort(sort: Sort): void {
    try {
        localStorage.setItem(SORT_KEY, sort);
    } catch {
        /* storage off - the choice just isn't remembered */
    }
}

/** An IPv6 address written out in full (eight 4-digit groups), so it sorts as text. */
function expandV6(ip: string): string {
    const bare = ip.toLowerCase().split('%')[0];
    const [head, tail] = bare.includes('::') ? bare.split('::') : [bare, null];
    const h = head ? head.split(':') : [];
    const t = tail ? tail.split(':') : [];
    const groups = tail === null ? h : [...h, ...Array(Math.max(0, 8 - h.length - t.length)).fill('0'), ...t];
    return groups.map((g) => g.padStart(4, '0')).join(':');
}

/**
 * Sort key for a management address: IPv4 in numeric order (so .9 comes before .10), then IPv6,
 * then devices without one.
 */
export function addressKey(ip: string | null): string {
    if (!ip) return '2';
    if (ip.includes(':')) return `1${expandV6(ip)}`;
    return `0${ip.split('.').map((n) => n.padStart(3, '0')).join('.')}`;
}

const byName = (a: GeoDevice, b: GeoDevice) => displayName(a).localeCompare(displayName(b), undefined, { numeric: true, sensitivity: 'base' });
const byAddress = (a: GeoDevice, b: GeoDevice) => {
    const ka = addressKey(a.mgmt_ip);
    const kb = addressKey(b.mgmt_ip);
    return ka < kb ? -1 : ka > kb ? 1 : byName(a, b);
};

const GROUPS: { status: GeoState; label: string; cls: string }[] = [
    { status: 'down', label: 'Down', cls: 'text-rose-300' },
    { status: 'up', label: 'Up', cls: 'text-white/45' },
    { status: 'unknown', label: 'Unknown', cls: 'text-white/45' },
    { status: 'paused', label: 'Paused', cls: 'text-white/45' },
];

// Desktop geometry: the header and filter above the list, and one row.
const TOP_H = 102;
const ROW_H = 32;
const HEAD_H = 24;
/** Rows listed per group (a whole site can be thousands): past this, a note asks for the filter. */
const GROUP_MAX = 200;
const NOTE_H = 28;
/** How long the pointer rests on a row before its device menu opens beside the list. Opening it
 *  loads the device's maps, so sweeping down the list mustn't open (and load) every row. */
const HOVER_MS = 250;

/**
 * A marker cluster's menu on the Geo page: the devices in it, down first, then sorted by name or
 * management address (the button at the top right swaps, and the choice is remembered), with a
 * filter for large clusters. Picking a device opens its usual device menu - beside the list on
 * desktop, in place of it on a phone (with a way back).
 */
export function GeoClusterMenu({ target, onClose, onMove }: { target: GeoClusterTarget; onClose: () => void; onMove?: OnMovePin }) {
    useEscape(onClose);
    const [q, setQ] = useState('');
    const [sort, setSort] = useState<Sort>(loadSort);
    const [sel, setSel] = useState<{ device: GeoDevice; top: number } | null>(null);
    const panelRef = useRef<HTMLDivElement>(null);
    const searchRef = useRef<HTMLInputElement>(null);

    const all = target.devices;
    const counts = useMemo(() => {
        const c = { up: 0, down: 0, unknown: 0, paused: 0 };
        for (const d of all) c[geoState(d)] += 1;
        return c;
    }, [all]);
    const groups = useMemo(() => {
        const needle = q.trim().toLowerCase();
        const shown =
            needle === ''
                ? all
                : all.filter((d) => [d.name, d.alias, d.mgmt_ip].some((f) => f?.toLowerCase().includes(needle)));
        const sorted = [...shown].sort(sort === 'address' ? byAddress : byName);
        // Each group lists its first GROUP_MAX; `more` counts the rest, which the filter narrows to.
        return GROUPS.map((g) => {
            const inGroup = sorted.filter((d) => geoState(d) === g.status);
            return { ...g, total: inGroup.length, items: inGroup.slice(0, GROUP_MAX), more: Math.max(0, inGroup.length - GROUP_MAX) };
        }).filter((g) => g.total > 0);
    }, [all, q, sort]);
    const matches = groups.reduce((n, g) => n + g.total, 0);
    const listed = groups.reduce((n, g) => n + g.items.length, 0);
    const notes = groups.filter((g) => g.more > 0).length;
    const moreNote = (g: { more: number }, big: boolean) =>
        g.more > 0 && (
            <p className={`px-2.5 text-white/45 ${big ? 'py-2 text-xs' : 'flex h-7 items-center text-[11px]'}`}>
                and {g.more} more - type in the filter to narrow it down
            </p>
        );

    // Desktop: a row's device menu opens on click, or once the pointer has rested on it.
    const hoverTimer = useRef(0);
    useEffect(() => () => window.clearTimeout(hoverTimer.current), []);

    const toggleSort = () => {
        const next: Sort = sort === 'address' ? 'name' : 'address';
        setSort(next);
        saveSort(next);
    };

    // The filter has the keyboard on desktop, so typing narrows a big cluster straight away.
    useEffect(() => { if (!target.sheet) searchRef.current?.focus({ preventScroll: true }); }, [target.sheet]);

    const title = `${all.length} devices here`;
    const summary = (
        <>
            {counts.down > 0 && <span className="text-rose-300">{counts.down} down</span>}
            {counts.down > 0 && counts.up > 0 && ' · '}
            {counts.up > 0 && `${counts.up} up`}
            {counts.unknown > 0 && `${counts.down + counts.up > 0 ? ' · ' : ''}${counts.unknown} unknown`}
            {counts.paused > 0 && `${counts.down + counts.up + counts.unknown > 0 ? ' · ' : ''}${counts.paused} paused`}
        </>
    );
    const sortButton = (big: boolean) => (
        <button
            type="button"
            onClick={toggleSort}
            title={sort === 'address' ? 'Sort by name instead' : 'Sort by address instead'}
            aria-label={sort === 'address' ? 'Sorted by address. Sort by name instead' : 'Sorted by name. Sort by address instead'}
            className={`flex shrink-0 items-center gap-1.5 rounded-full bg-white/5 font-medium text-white/75 ring-1 ring-white/10 hover:text-white ${big ? 'h-9 px-3 text-[13px]' : 'h-7 px-2.5 text-xs'}`}
        >
            {sort === 'address' ? 'Address' : 'Name'}
            <ArrowsDownUp weight="bold" className={big ? 'h-3.5 w-3.5' : 'h-3 w-3'} />
        </button>
    );
    const filter = (big: boolean) => (
        <label className={`flex shrink-0 items-center gap-2 rounded-lg bg-white/5 ring-1 ring-white/10 focus-within:ring-emerald-400/40 ${big ? 'h-11 rounded-xl px-3' : 'h-8 px-2.5'}`}>
            <MagnifyingGlass weight="bold" className="h-3.5 w-3.5 shrink-0 text-white/45" />
            <input
                ref={searchRef}
                value={q}
                onChange={(e) => { setQ(e.target.value); setSel(null); }}
                placeholder="Filter these devices"
                aria-label="Filter these devices"
                className={`w-full border-0 bg-transparent text-white/90 outline-none placeholder:text-white/35 ${big ? 'text-[15px]' : 'text-[13px]'}`}
            />
        </label>
    );
    // Address, and for a down device how long it's been down.
    const rowEnd = (d: GeoDevice, big: boolean) => (
        <>
            <span className={`shrink-0 font-mono ${big ? 'text-xs' : 'text-[11px]'} text-white/45`}>{d.mgmt_ip ?? '-'}</span>
            {downFor(d) && <span className={`shrink-0 text-right ${big ? 'text-xs' : 'min-w-[1.75rem] text-[11px]'} text-rose-300`}>{downFor(d)}</span>}
        </>
    );

    if (target.sheet) {
        return (
            <Sheet label={sel ? displayName(sel.device) : title} onClose={onClose}>
                {sel ? (
                    <>
                        <button onClick={() => setSel(null)} className="flex h-10 shrink-0 items-center gap-1.5 self-start rounded-lg pl-0.5 pr-2 text-sm font-medium text-emerald-300 active:bg-white/5">
                            <CaretLeft weight="bold" className="h-4 w-4" /> {title}
                        </button>
                        <DeviceSheetBody device={sel.device} onClose={onClose} onMove={onMove} />
                    </>
                ) : (
                    <>
                        <div className="flex shrink-0 items-center gap-2 px-1 pb-2.5">
                            <div className="min-w-0 flex-1">
                                <div className="text-base font-semibold text-white">{title}</div>
                                <div className="text-xs text-white/55">{summary}</div>
                            </div>
                            {sortButton(true)}
                            <CloseButton onClose={onClose} />
                        </div>
                        {filter(true)}
                        <div className="mt-2 overflow-y-auto">
                            {groups.map((g) => (
                                <div key={g.status}>
                                    <p className={`flex h-7 items-end px-2 pb-1 text-[11px] font-semibold uppercase tracking-wider ${g.cls}`}>{g.label} ({g.total})</p>
                                    {g.items.map((d) => (
                                        <button key={d.id} onClick={() => setSel({ device: d, top: 0 })} className="flex h-12 w-full items-center gap-3 rounded-lg px-2 text-left text-[15px] text-white/90 active:bg-white/[0.06]">
                                            <GeoDot d={d} big />
                                            <span className="min-w-0 flex-1 truncate">{displayName(d)}</span>
                                            {rowEnd(d, true)}
                                            <CaretRight weight="bold" className="h-3.5 w-3.5 shrink-0 text-white/45" />
                                        </button>
                                    ))}
                                    {moreNote(g, true)}
                                </div>
                            ))}
                            {matches === 0 && <p className="px-2 py-3 text-sm text-white/45">No devices match.</p>}
                        </div>
                    </>
                )}
            </Sheet>
        );
    }

    // Desktop: at the pointer, kept inside the view; the list scrolls past a screenful. The device
    // menu opens level with the row it's for, on whichever side has room.
    const listMax = Math.max(ROW_H * 4, Math.min(420, target.height - 16 - TOP_H - 8));
    const listH = Math.min(listMax, groups.length * HEAD_H + listed * ROW_H + notes * NOTE_H + 8);
    const panelH = TOP_H + listH;
    const left = target.x + MENU_W > target.width - 8 ? Math.max(8, target.x - MENU_W) : target.x;
    const top = target.y + panelH > target.height - 8 ? Math.max(8, target.height - 8 - panelH) : target.y;
    const devRight = left + MENU_W + 4 + MENU_W <= target.width - 8;
    const devTop = sel ? Math.min(Math.max(sel.top - 4, 8 - top), target.height - 8 - menuHeight(!!onMove) - top) : 0;

    const pick = (d: GeoDevice, row: HTMLElement) => {
        window.clearTimeout(hoverTimer.current);
        const panel = panelRef.current;
        if (!panel) return;
        setSel({ device: d, top: row.getBoundingClientRect().top - panel.getBoundingClientRect().top });
    };
    const pickSoon = (d: GeoDevice, row: HTMLElement) => {
        window.clearTimeout(hoverTimer.current);
        hoverTimer.current = window.setTimeout(() => pick(d, row), HOVER_MS);
    };

    return (
        <Backdrop onClose={onClose}>
            <div ref={panelRef} role="menu" aria-label={title} className={PANEL} style={{ left, top }} onContextMenu={(e) => e.preventDefault()}>
                <div className="flex h-[58px] items-center gap-2 border-b border-white/[0.08] pl-3 pr-2">
                    <div className="min-w-0 flex-1">
                        <div className="text-[13px] font-semibold text-white">{title}</div>
                        <div className="text-[11px] text-white/55">{summary}</div>
                    </div>
                    {sortButton(false)}
                </div>
                <div className="px-2 pb-1 pt-2">{filter(false)}</div>
                {/* Scrolling would leave the device menu beside the wrong row, so it closes. */}
                <div className="overflow-y-auto px-1 pb-1" style={{ maxHeight: listMax }} onScroll={() => sel && setSel(null)}>
                    {groups.map((g) => (
                        <div key={g.status}>
                            <p className={`flex h-6 items-center px-2.5 text-[10px] font-semibold uppercase tracking-wider ${g.cls}`}>{g.label} ({g.total})</p>
                            {g.items.map((d) => (
                                <button
                                    key={d.id}
                                    role="menuitem"
                                    aria-haspopup="menu"
                                    aria-expanded={sel?.device.id === d.id}
                                    onMouseEnter={(e) => pickSoon(d, e.currentTarget)}
                                    onMouseLeave={() => window.clearTimeout(hoverTimer.current)}
                                    onFocus={(e) => pickSoon(d, e.currentTarget)}
                                    onClick={(e) => pick(d, e.currentTarget)}
                                    className={`flex h-8 w-full items-center gap-2.5 whitespace-nowrap rounded-lg pl-2.5 pr-2 text-left text-[13px] text-white/85 focus-visible:outline-none ${sel?.device.id === d.id ? 'bg-white/[0.07]' : 'hover:bg-white/[0.04]'}`}
                                >
                                    <GeoDot d={d} />
                                    <span className="min-w-0 flex-1 truncate" title={displayName(d)}>{displayName(d)}</span>
                                    {rowEnd(d, false)}
                                    <CaretRight weight="bold" className="h-3 w-3 shrink-0 text-white/45" />
                                </button>
                            ))}
                            {moreNote(g, false)}
                        </div>
                    ))}
                    {matches === 0 && <p className="px-2.5 py-2.5 text-xs text-white/45">No devices match.</p>}
                </div>

                {sel && (
                    <DevicePanel
                        key={sel.device.id}
                        device={sel.device}
                        onClose={onClose}
                        onMove={onMove}
                        focus={false}
                        style={{ top: devTop, left: devRight ? MENU_W + 4 : -(MENU_W + 4) }}
                        left={devRight ? left + MENU_W + 4 : left - 4 - MENU_W}
                        viewWidth={target.width}
                    />
                )}
            </div>
        </Backdrop>
    );
}
