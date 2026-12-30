import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, type KeyboardEvent, type MouseEvent, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { AppWindow, ArrowSquareOut, CaretDown, CaretRight, DotsThree, Globe, Graph, LockSimple, MapTrifold, Path, Terminal, TreeStructure } from '@phosphor-icons/react';
import { StatusDot } from '../../../components/StatusDot';
import { httpsUrl, httpUrl, sshUrl, winboxUrl } from '../../../lib/deviceLinks';
import { mapPath, navigateTo } from '../../../lib/shellStore';
import type { NetworkMap } from '../../../types';
import { useDeviceSummary } from '../../device-page/api/devicePage';
import { devicePath } from '../../device-page/lib/location';
import { useMaps } from '../../maps/api/maps';
import { TraceModal } from '../../topology/components/TraceModal';
import type { CheckedDevice, Scope } from '../api/topologies';
import { scopeUrl, type Step } from '../lib/scope';
import { countBehind } from '../lib/tree';

const MARGIN = 8;
const MENU_W = 270;
const SUB_W = 300;
const panel = 'rounded-2xl bg-surface/95 p-1.5 shadow-[0_20px_60px_-15px_rgba(0,0,0,0.9)] ring-1 ring-white/10 backdrop-blur-xl';
const item = 'flex w-full items-center gap-2.5 rounded-xl px-2.5 py-2 text-left text-[13px] text-white/85 hover:bg-white/10 focus-visible:bg-white/10 focus-visible:outline-none';
const tool = 'flex items-center justify-center gap-1 rounded-lg px-1.5 py-1.5 text-[11px] text-white/80 ring-1 ring-white/10 hover:bg-white/10 focus-visible:bg-white/10 focus-visible:outline-none';

/** "Parent › " for a sub-map, so two maps with the same name can be told apart. */
function parentsOf(id: number, byId: Map<number, NetworkMap>): string {
    let out = '';
    let up = byId.get(id)?.parent_map_id ?? null;
    for (let i = 0; up !== null && i < 8; i++) {
        const m = byId.get(up);
        if (!m) break;
        out = `${m.name} › ${out}`;
        up = m.parent_map_id;
    }
    return out;
}

/**
 * Right-click menu for a device, on the diagram and in the tables. The page only looks, so nothing here changes
 * anything: the device or its map in a new tab, a check of just this part of the network, and
 * ways to reach the device.
 */
function DeviceMenu({ device: d, x, y, narrowTo, onDiagram, onTrace, onClose }: {
    device: CheckedDevice;
    x: number;
    y: number;
    /** The address of the check for this device and what's behind it; null when nothing is, or it's the one shown. */
    narrowTo: string | null;
    /** Show it on the diagram; absent when this is the diagram. */
    onDiagram?: () => void;
    onTrace: () => void;
    onClose: () => void;
}) {
    const ref = useRef<HTMLDivElement>(null);
    const [pos, setPos] = useState({ x, y });
    const [mapsOpen, setMapsOpen] = useState(false);
    const { data: summary, isError } = useDeviceSummary(d.id);
    const { data: allMaps } = useMaps();
    const maps = useMemo(() => {
        const byId = new Map((allMaps ?? []).map((m) => [m.id, m]));
        return summary?.maps.map((m) => ({ ...m, parents: parentsOf(m.id, byId) }));
    }, [summary, allMaps]);

    useLayoutEffect(() => {
        const box = ref.current!.getBoundingClientRect();
        setPos({ x: Math.max(MARGIN, Math.min(x, window.innerWidth - box.width - MARGIN)), y: Math.max(MARGIN, Math.min(y, window.innerHeight - box.height - MARGIN)) });
    }, [x, y, mapsOpen, summary, isError]);
    useEffect(() => ref.current?.querySelector<HTMLElement>('[role=menuitem]')?.focus({ preventScroll: true }), []);

    const onKeyDown = (e: KeyboardEvent<HTMLDivElement>) => {
        e.stopPropagation(); // the diagram's own keys stay out of it
        if (e.key === 'Escape' || e.key === 'Tab') {
            e.preventDefault();
            onClose();
        }
        const step = { ArrowDown: 1, ArrowUp: -1 }[e.key];
        if (!step) return;
        e.preventDefault();
        const all = [...ref.current!.querySelectorAll<HTMLElement>('[role=menuitem]:not([aria-disabled=true])')];
        all[(all.indexOf(document.activeElement as HTMLElement) + step + all.length) % all.length]?.focus();
    };

    const icon = 'h-4 w-4 shrink-0 text-white/60';
    const newTab = <ArrowSquareOut className="h-3.5 w-3.5 shrink-0 text-white/45" aria-hidden="true" />;
    const mapUrl = (m: { id: number; name: string }) => `${mapPath(m.id, m.name)}?device=${d.id}`;
    const off = (text: string, note?: string) => (
        <div role="menuitem" aria-disabled="true" className={`${item} cursor-default !text-white/45 hover:!bg-transparent`}>
            <MapTrifold className="h-4 w-4 shrink-0" /> <span className="flex-1">{text}</span>
            {note && <span className="text-[11px]">{note}</span>}
        </div>
    );
    const link = (href: string, text: string, i: ReactNode, web = false) => (
        <a role="menuitem" href={href} onClick={onClose} {...(web ? { target: '_blank', rel: 'noopener noreferrer' } : {})} className={tool}>{i}{text}</a>
    );
    const small = 'h-3.5 w-3.5';
    // No room for a second panel beside the menu on a phone: the maps open inside it.
    const inline = window.innerWidth < MENU_W + SUB_W + 2 * MARGIN;
    const subLeft = !inline && pos.x + MENU_W + SUB_W + MARGIN > window.innerWidth;

    return createPortal(
        <>
            <div className="fixed inset-0 z-40" onClick={onClose} onContextMenu={(e) => { e.preventDefault(); onClose(); }} />
            <div ref={ref} role="menu" aria-label={d.name} onKeyDown={onKeyDown} onContextMenu={(e) => e.preventDefault()} style={{ left: pos.x, top: pos.y, width: MENU_W }} className={`fixed z-50 ${panel}`}>
                <div className="flex items-center gap-2 px-2.5 pb-2 pt-1.5">
                    <StatusDot status={d.status} paused={d.paused} pausedAt={d.facts.paused_at} />
                    <span className="min-w-0 flex-1 truncate text-[13px] font-semibold text-white">{d.name}</span>
                    <span className="shrink-0 font-mono text-[11px] text-white/55">{d.mgmt_ip ?? 'No IP'}</span>
                </div>
                <a role="menuitem" href={devicePath(d.id)} target="_blank" rel="noopener" onClick={onClose} onMouseEnter={() => setMapsOpen(false)} className={item}>
                    <AppWindow className={icon} /> <span className="flex-1">Open device in new tab</span>{newTab}
                </a>
                {!maps ? off('View on map in new tab', isError ? "Couldn't load" : 'Loading…') : maps.length === 0 ? off('Not on any map') : maps.length === 1 ? (
                    <a role="menuitem" href={mapUrl(maps[0])} target="_blank" rel="noopener" onClick={onClose} title={`${maps[0].parents}${maps[0].name}`} className={item}>
                        <MapTrifold className={icon} /> <span className="flex-1">View on map in new tab</span>{newTab}
                    </a>
                ) : (
                    <div className="relative" onMouseEnter={() => setMapsOpen(true)} onMouseLeave={() => !inline && setMapsOpen(false)}>
                        <button type="button" role="menuitem" aria-haspopup="menu" aria-expanded={mapsOpen} onClick={() => setMapsOpen(true)} onKeyDown={(e) => { if (e.key === 'ArrowRight') setMapsOpen(true); if (e.key === 'ArrowLeft') setMapsOpen(false); }} className={`${item} ${mapsOpen ? 'bg-white/10' : ''}`}>
                            <MapTrifold className={icon} /> <span className="flex-1">View on map in new tab</span>
                            <span className="font-mono text-[11px] text-white/55">{maps.length}</span>
                            {inline ? <CaretDown weight="bold" className="h-3 w-3 text-white/50" /> : <CaretRight weight="bold" className="h-3 w-3 text-white/50" />}
                        </button>
                        {mapsOpen && (
                            // Padding, not margin, so the pointer can cross the gap.
                            <div className={inline ? 'pl-4' : `absolute top-[-6px] ${subLeft ? 'right-full pr-2' : 'left-full pl-2'}`}>
                                <div role="menu" aria-label="View on map in new tab" style={inline ? undefined : { width: SUB_W }} className={`overflow-y-auto ${inline ? 'max-h-44' : `max-h-80 ${panel}`}`}>
                                    {maps.map((m) => (
                                        <a key={m.id} role="menuitem" href={mapUrl(m)} target="_blank" rel="noopener" onClick={onClose} title={`${m.parents}${m.name}`} className={item}>
                                            <MapTrifold weight="bold" className="h-3.5 w-3.5 shrink-0 text-emerald-300" />
                                            <span className="min-w-0 flex-1 truncate"><span className="text-white/55">{m.parents}</span>{m.name}</span>{newTab}
                                        </a>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>
                )}
                {onDiagram && (
                    <button type="button" role="menuitem" onClick={() => { onClose(); onDiagram(); }} onMouseEnter={() => setMapsOpen(false)} className={item}>
                        <Graph className={icon} /> <span className="flex-1">Show on diagram</span>
                    </button>
                )}
                {narrowTo && (
                    <a
                        role="menuitem"
                        href={narrowTo}
                        onClick={(e) => {
                            onClose();
                            if (e.ctrlKey || e.metaKey || e.shiftKey) return; // a new tab or window, as for any link
                            e.preventDefault();
                            navigateTo(narrowTo);
                        }}
                        onAuxClick={onClose}
                        onMouseEnter={() => setMapsOpen(false)}
                        className={item}
                    >
                        <TreeStructure className={icon} /> <span className="flex-1">Show only this and what's behind it</span>
                    </a>
                )}
                {d.mgmt_ip && (
                    <div onMouseEnter={() => setMapsOpen(false)}>
                        <div className="my-1 h-px bg-white/10" />
                        <p className="px-2.5 pb-1 pt-0.5 text-[11px] font-semibold uppercase tracking-wider text-white/55">Tools</p>
                        <div className="grid grid-cols-3 gap-1 px-1 pb-1">
                            {link(winboxUrl(d.mgmt_ip), 'Winbox', <AppWindow className={small} />)}
                            {link(sshUrl(d.mgmt_ip), 'SSH', <Terminal className={small} />)}
                            <button type="button" role="menuitem" onClick={() => { onClose(); onTrace(); }} title="Live hop-by-hop trace from this server to the device (MTR)" className={tool}><Path className={small} />Trace</button>
                            {link(httpUrl(d.mgmt_ip), 'HTTP', <Globe className={small} />, true)}
                            {link(httpsUrl(d.mgmt_ip), 'HTTPS', <LockSimple className={small} />, true)}
                        </div>
                    </div>
                )}
            </div>
        </>,
        document.body,
    );
}

interface Opened {
    device: CheckedDevice;
    x: number;
    y: number;
    /** The button it was opened from, which gets the focus back. */
    from?: HTMLElement;
}

export interface DeviceMenuHandle {
    /** The device whose menu is open, to mark its row. */
    openFor: number | null;
    /** The menu or a trace is open. */
    busy: boolean;
    open: (device: CheckedDevice, x: number, y: number, from?: HTMLElement) => void;
    /** Draw this once, anywhere. */
    element: ReactNode;
}

/** One device menu for a whole view. `view` is the tab that "Show only this" keeps to (null: the tree). */
export function useDeviceMenu({ devices, scope, trail, view, onDiagram }: {
    devices: CheckedDevice[];
    scope: Scope;
    trail: Step[];
    view: string | null;
    onDiagram?: (id: number) => void;
}): DeviceMenuHandle {
    const [menu, setMenu] = useState<Opened | null>(null);
    const [tracing, setTracing] = useState<CheckedDevice | null>(null);
    const behind = useMemo(() => countBehind(devices), [devices]);
    const open = useCallback((device: CheckedDevice, x: number, y: number, from?: HTMLElement) => setMenu({ device, x, y, from }), []);
    const close = () => {
        menu?.from?.focus({ preventScroll: true });
        setMenu(null);
    };
    const d = menu?.device;
    const narrow = d && (behind.get(d.id) ?? 0) > 0 && !(scope.kind === 'device' && scope.id === d.id);
    return {
        openFor: d?.id ?? null,
        busy: menu !== null || tracing !== null,
        open,
        element: (
            <>
                {menu && d && (
                    <DeviceMenu
                        key={d.id}
                        device={d}
                        x={menu.x}
                        y={menu.y}
                        narrowTo={narrow ? scopeUrl({ kind: 'device', id: d.id }, [...trail, scope].slice(-10), view) : null}
                        onDiagram={onDiagram && (() => onDiagram(d.id))}
                        onTrace={() => setTracing(d)}
                        onClose={close}
                    />
                )}
                {tracing?.mgmt_ip && <TraceModal deviceId={tracing.id} deviceName={tracing.name} targetIp={tracing.mgmt_ip} onClose={() => setTracing(null)} />}
            </>
        ),
    };
}

/** Right-click on a table row. Links (but the row's own device) and selected text keep the browser's own menu, for copying. */
export function rowMenu(menu: DeviceMenuHandle, d: CheckedDevice) {
    return (e: MouseEvent<HTMLElement>) => {
        const picked = window.getSelection();
        if ((e.target as HTMLElement).closest(`a:not([data-device="${d.id}"] a)`) || (picked && !picked.isCollapsed && picked.containsNode(e.target as globalThis.Node, true))) return;
        e.preventDefault();
        menu.open(d, e.clientX, e.clientY);
    };
}

/**
 * The same menu from a button, for a row with the `group` class: shown while the row is pointed at,
 * and always where there's no pointer to do that with. Its cell sticks to the right edge, so it's in
 * reach when the table is wider than the screen.
 */
export function RowMenuCell({ menu, device: d }: { menu: DeviceMenuHandle; device: CheckedDevice | null }) {
    const on = d !== null && menu.openFor === d.id;
    return (
        <td className="sticky right-0 w-11 px-2 py-1.5 text-right align-top">
            {d && (
                <button
                    type="button"
                    aria-haspopup="menu"
                    aria-expanded={on}
                    aria-label={`Menu for ${d.name}`}
                    title="Menu (or right-click the row)"
                    onClick={(e) => {
                        const box = e.currentTarget.getBoundingClientRect();
                        menu.open(d, box.right - MENU_W, box.bottom + 4, e.currentTarget);
                    }}
                    className={`inline-grid h-7 w-7 place-items-center rounded-lg bg-surface-2 text-white/80 ring-1 ring-white/15 transition-opacity hover:text-white focus-visible:opacity-100 group-hover:opacity-100 [@media(hover:none)]:opacity-100 ${on ? 'opacity-100' : 'opacity-0'}`}
                >
                    <DotsThree weight="bold" className="h-4 w-4" />
                </button>
            )}
        </td>
    );
}
