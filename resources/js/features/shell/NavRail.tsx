import { MapTrifold, GlobeHemisphereWest, Buildings, TreeStructure, SquaresFour, ListDashes, MagnifyingGlass, ChartLine, Wind, Wrench, Warning, Pulse, Bell, ArrowCircleUp, Archive, Scroll, GearSix, DownloadSimple, X, CaretDoubleLeft, CaretDoubleRight, type Icon } from '@phosphor-icons/react';
import { useView, setView, useNavOpen, setNavOpen, useNavCollapsed, setNavCollapsed, type View } from '../../lib/shellStore';
import { useUpdateCheck } from '../settings/api/updateCheck';
import { MapLegend } from './MapLegend';
import { useCurrentUser } from '../auth/api/auth';

const ITEMS: { id: View; label: string; icon: Icon }[] = [
    { id: 'map', label: 'Map', icon: MapTrifold },
    { id: 'geo', label: 'Geo map', icon: GlobeHemisphereWest },
    { id: 'sites', label: 'Sites', icon: Buildings },
    { id: 'topologies', label: 'Topologies', icon: TreeStructure },
    { id: 'dashboard', label: 'Dashboard', icon: SquaresFour },
    { id: 'devices', label: 'Devices', icon: ListDashes },
    { id: 'discovery', label: 'Discovery', icon: MagnifyingGlass },
    { id: 'graphs', label: 'Graphs', icon: ChartLine },
    { id: 'smokeshow', label: 'Smokeshow', icon: Wind },
    { id: 'tools', label: 'Tools', icon: Wrench },
    { id: 'availability', label: 'Availability', icon: Pulse },
    { id: 'outages', label: 'Outages', icon: Warning },
    { id: 'syslog', label: 'Syslog', icon: Scroll },
    { id: 'alerts', label: 'Alerts', icon: Bell },
    { id: 'upgrades', label: 'Upgrades', icon: ArrowCircleUp },
    { id: 'backups', label: 'Backups', icon: Archive },
    { id: 'import', label: 'Import', icon: DownloadSimple },
    { id: 'settings', label: 'Settings', icon: GearSix },
];

/** A page's name as the nav shows it, for the top bar's breadcrumb. The device page sits under Devices. */
export function viewLabel(view: View): string {
    const id = view === 'device' ? 'devices' : view;
    return ITEMS.find((it) => it.id === id)?.label ?? '';
}

/** The nav body - shared by the desktop rail and the mobile drawer so the two stay
 *  in lock-step. Tapping an item navigates and closes the drawer (a no-op at lg+). */
function NavContent({ outageCount, alertCount, collapsible = false }: { outageCount: number; alertCount: number; collapsible?: boolean }) {
    const view = useView();
    const { data: me } = useCurrentUser();
    // Outages (and Availability, which shows the same data) is hidden from a restricted operator who
    // hasn't been given it (directly or by a group).
    // Syslog isn't open to a restricted operator at all (messages from unassigned senders can't be
    // scoped to their maps), and neither is Topologies: a check names devices from the whole site.
    const items = ITEMS.filter((it) => ((it.id !== 'outages' && it.id !== 'availability') || me?.can_view_outages !== false) && ((it.id !== 'syslog' && it.id !== 'topologies') || me?.restricted !== true));
    // This install's version, from the update-check endpoint (VERSION file / MYMATE_VERSION).
    const { data: update } = useUpdateCheck();
    const version = update?.current ? (update.current === 'dev' ? 'dev' : `v${update.current}`) : '';

    return (
        <>
            <div className="flex items-center justify-between">
                <p className="px-2 pt-1 text-[10px] font-medium uppercase tracking-[0.2em] text-white/30">Workspace</p>
                {/* The desktop rail only: fold the menu into the top bar's hamburger. */}
                {collapsible && (
                    <button
                        onClick={() => setNavCollapsed(true)}
                        title="Collapse menu"
                        aria-label="Collapse menu"
                        className="rounded-lg p-1 text-white/35 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-white/80"
                    >
                        <CaretDoubleLeft weight="bold" className="h-3.5 w-3.5" />
                    </button>
                )}
            </div>

            <ul className="space-y-0.5">
                {items.map((it) => {
                    const active = view === it.id || (view === 'device' && it.id === 'devices');
                    const Icon = it.icon;
                    return (
                        <li key={it.id}>
                            <button
                                onClick={() => {
                                    setView(it.id);
                                    setNavOpen(false);
                                }}
                                data-active={active || undefined}
                                className={`mm-nav group flex w-full items-center gap-3 rounded-xl px-3 py-2 text-sm transition-all duration-300 ease-fluid ${
                                    active
                                        ? 'bg-white/[0.06] text-white ring-1 ring-white/10'
                                        : 'text-white/55 hover:bg-white/[0.03] hover:text-white/85'
                                }`}
                            >
                                <Icon
                                    weight={active ? 'fill' : 'light'}
                                    className={`h-[18px] w-[18px] ${active ? 'text-emerald-300' : ''}`}
                                />
                                <span className="flex-1 text-left">{it.label}</span>
                                {it.id === 'outages' && outageCount > 0 ? (
                                    <span className="mm-badge rounded-full bg-amber-500/20 px-1.5 text-[10px] font-semibold tabular-nums text-amber-300 ring-1 ring-amber-400/20">
                                        {outageCount}
                                    </span>
                                ) : null}
                                {it.id === 'alerts' && alertCount > 0 ? (
                                    <span title="Alerts firing now" className="mm-badge mm-badge-rose rounded-full bg-rose-500/20 px-1.5 text-[10px] font-semibold tabular-nums text-rose-300 ring-1 ring-rose-400/20">
                                        {alertCount}
                                    </span>
                                ) : null}
                            </button>
                        </li>
                    );
                })}
            </ul>

            <div className="mt-auto space-y-4">
                <MapLegend />
                <div className="mm-sysbox rounded-xl bg-white/[0.02] p-3 font-mono text-[10px] leading-relaxed text-white/30 ring-1 ring-white/[0.06]">
                    <div>server - my-mate</div>
                    <div>fping 5s - snmp 12s</div>
                    <div>my-mate {version || '...'}</div>
                </div>
            </div>
        </>
    );
}

/** Left workspace rail - switches the active view; legend + engine footer pinned to the bottom.
 *  Responsive: a static column at `lg`+, a hamburger-triggered off-canvas drawer below. The
 *  user can also collapse the column, and the drawer then serves wide screens too.
 *  `outageCount` is the live number of ongoing outages (badge), `alertCount` the alerts firing now,
 *  both passed from AppShell. */
export function NavRail({ outageCount = 0, alertCount = 0 }: { outageCount?: number; alertCount?: number }) {
    const navOpen = useNavOpen();
    // Folded away by the user: the drawer + hamburger then serve wide screens too.
    const collapsed = useNavCollapsed();

    return (
        <>
            {/* Desktop / large screens: a static column in the shell row. */}
            <nav className={`mm-navrail z-10 hidden min-h-0 w-52 shrink-0 flex-col gap-6 overflow-y-auto border-r border-white/10 bg-white/[0.02] p-3 backdrop-blur-2xl ${collapsed ? '' : 'lg:flex'}`}>
                <NavContent outageCount={outageCount} alertCount={alertCount} collapsible />
            </nav>

            {/* Phone / tablet: an off-canvas drawer (below lg) that slides in over the map.
                Always mounted so it can animate; pointer-events gated while closed. */}
            <div
                className={`fixed inset-0 z-40 ${collapsed ? '' : 'lg:hidden'} ${navOpen ? '' : 'pointer-events-none'}`}
                aria-hidden={!navOpen}
            >
                <div
                    className={`absolute inset-0 bg-black/60 backdrop-blur-sm transition-opacity duration-300 ease-fluid ${
                        navOpen ? 'opacity-100' : 'opacity-0'
                    }`}
                    onClick={() => setNavOpen(false)}
                />
                <nav
                    className={`absolute inset-y-0 left-0 flex w-64 max-w-[80vw] flex-col gap-6 border-r border-white/10 bg-surface/95 p-3 pt-[max(0.75rem,env(safe-area-inset-top))] pb-[max(0.75rem,env(safe-area-inset-bottom))] shadow-[0_30px_80px_-20px_rgba(0,0,0,0.9)] backdrop-blur-2xl transition-transform duration-300 ease-fluid ${
                        navOpen ? 'translate-x-0' : '-translate-x-full'
                    }`}
                >
                    <button
                        onClick={() => setNavOpen(false)}
                        title="Close menu"
                        className="absolute right-2 top-2 rounded-lg p-1.5 text-white/40 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-white/80"
                    >
                        <X weight="bold" className="h-4 w-4" />
                    </button>
                    {/* Folded away on a wide screen: put the menu back as a fixed column. Below lg
                        there's no room for one, so it's offered at lg+ only. */}
                    {collapsed && (
                        <button
                            onClick={() => setNavCollapsed(false)}
                            title="Keep menu open"
                            aria-label="Keep menu open"
                            className="absolute right-10 top-2 hidden rounded-lg p-1.5 text-white/40 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-white/80 lg:block"
                        >
                            <CaretDoubleRight weight="bold" className="h-4 w-4" />
                        </button>
                    )}
                    <NavContent outageCount={outageCount} alertCount={alertCount} />
                </nav>
            </div>
        </>
    );
}
