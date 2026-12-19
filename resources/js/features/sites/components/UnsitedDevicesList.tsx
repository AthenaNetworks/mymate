import { useEffect, useMemo, useRef, useState } from 'react';
import { StatusDot } from '../../../components/StatusDot';
import { CaretDown, CaretUp } from '@phosphor-icons/react';
import { useIsAdmin } from '../../auth/api/auth';
import { pushToast } from '../../../lib/toast';
import { validationMessage } from '../../../lib/apiClient';
import { mapPath, navigateTo } from '../../../lib/shellStore';
import { openDevicePage } from '../../device-page/lib/location';
import {
    useMoveDevicesToSite,
    useSaveSite,
    useSiteKinds,
    useSitesPage,
    useUnsitedDevices,
    type UnsitedDevice,
} from '../api/sites';
import { card, field, openSites, primaryBtn, quietBtn, td, th } from '../lib/ui';

/**
 * The Sites page's "Devices without a site" tab: every device at no site, with the grouping Site
 * health puts it in and the maps it's on. Tick devices (or a whole grouping) and put them at a
 * site, or make a new site from them. Devices taken off a site by hand are hidden unless asked for.
 */

const TYPE_LABEL: Record<string, string> = { router: 'Router', switch: 'Switch', ap: 'AP', server: 'Server', internet: 'Internet', unknown: 'Other' };
const STATUS_LABEL: Record<string, string> = { up: 'Up', down: 'Down', unknown: 'Unknown' };
const STATUS_TONE: Record<string, string> = {
    up: 'bg-emerald-500/15 text-emerald-300',
    down: 'bg-rose-500/15 text-rose-300',
    unknown: 'bg-white/[0.08] text-white/70',
};
const PAGE = 200;

type SortCol = 'device' | 'address' | 'type' | 'status' | 'group' | 'maps';
type Sort = { col: SortCol; dir: 'asc' | 'desc' };

const name = (d: UnsitedDevice) => d.alias || d.name;

/** An IPv4 address as a number, for sorting; anything else sorts last. */
function ipKey(ip: string | null): number {
    const m = ip?.match(/^(\d+)\.(\d+)\.(\d+)\.(\d+)$/);
    return m ? ((+m[1] * 256 + +m[2]) * 256 + +m[3]) * 256 + +m[4] : Number.MAX_SAFE_INTEGER;
}

export function UnsitedDevicesList() {
    const isAdmin = useIsAdmin();
    const { data: devices, isLoading, isError } = useUnsitedDevices(isAdmin);
    const { data: sites } = useSitesPage();
    const move = useMoveDevicesToSite();
    const [q, setQ] = useState('');
    const [type, setType] = useState('');
    const [group, setGroup] = useState('');
    const [map, setMap] = useState('');
    const [withManual, setWithManual] = useState(false);
    const [sort, setSort] = useState<Sort>({ col: 'group', dir: 'asc' });
    const [limit, setLimit] = useState(PAGE);
    const [picked, setPicked] = useState<Set<number>>(() => new Set());

    const siteName = useMemo(() => new Map((sites ?? []).map((s) => [s.id, s.name])), [sites]);
    const manualCount = useMemo(() => (devices ?? []).filter((d) => d.manual).length, [devices]);
    const pool = useMemo(() => (devices ?? []).filter((d) => withManual || !d.manual), [devices, withManual]);

    // How many of the devices in play share each grouping, for "tick all" and the group sort.
    const groupSize = useMemo(() => {
        const n = new Map<string, number>();
        for (const d of pool) if (d.group) n.set(d.group.key, (n.get(d.group.key) ?? 0) + 1);
        return n;
    }, [pool]);

    const groupOptions = useMemo(() => {
        const seen = new Map<string, string>();
        for (const d of pool) if (d.group && !seen.has(d.group.key)) seen.set(d.group.key, groupTitle(d, siteName));
        // A grouping of one is "On its own", which has its own entry.
        return [...seen.entries()]
            .filter(([key]) => (groupSize.get(key) ?? 0) > 1 || key.startsWith('site:')).sort((a, b) => (groupSize.get(b[0]) ?? 0) - (groupSize.get(a[0]) ?? 0) || a[1].localeCompare(b[1]));
    }, [pool, groupSize, siteName]);

    const mapOptions = useMemo(() => {
        const seen = new Map<number, string>();
        for (const d of pool) for (const m of d.maps) seen.set(m.id, m.name);
        return [...seen.entries()].sort((a, b) => a[1].localeCompare(b[1]));
    }, [pool]);
    const noMapCount = useMemo(() => pool.filter((d) => !d.maps.length).length, [pool]);

    const shown = useMemo(() => {
        const needle = q.trim().toLowerCase();
        const rows = pool.filter(
            (d) =>
                (!type || d.device_type === type) &&
                (!group || (group === 'none' ? !d.group || (groupSize.get(d.group.key) ?? 0) <= 1 : d.group?.key === group)) &&
                (!map || (map === 'none' ? !d.maps.length : d.maps.some((m) => String(m.id) === map))) &&
                (!needle || [d.name, d.alias, d.mgmt_ip, ...d.maps.map((m) => m.name)].some((v) => v?.toLowerCase().includes(needle))),
        );
        const byName = (a: UnsitedDevice, b: UnsitedDevice) => name(a).localeCompare(name(b), undefined, { numeric: true });
        const cmp: Record<SortCol, (a: UnsitedDevice, b: UnsitedDevice) => number> = {
            device: byName,
            address: (a, b) => ipKey(a.mgmt_ip) - ipKey(b.mgmt_ip),
            type: (a, b) => (TYPE_LABEL[a.device_type] ?? a.device_type).localeCompare(TYPE_LABEL[b.device_type] ?? b.device_type),
            status: (a, b) => (a.paused ? 'paused' : a.status).localeCompare(b.paused ? 'paused' : b.status),
            // Biggest grouping first, devices on their own last; a router before what's behind it.
            group: (a, b) =>
                (b.group ? groupSize.get(b.group.key) ?? 0 : -1) - (a.group ? groupSize.get(a.group.key) ?? 0 : -1) ||
                (a.group?.key ?? '').localeCompare(b.group?.key ?? '') ||
                Number(b.group?.key === `router:${b.id}`) - Number(a.group?.key === `router:${a.id}`),
            // Devices on no map first: they're the ones nobody has looked at.
            maps: (a, b) => (a.maps[0]?.name ?? '').localeCompare(b.maps[0]?.name ?? '') || a.maps.length - b.maps.length,
        };
        const dir = sort.dir === 'asc' ? 1 : -1;
        return rows.sort((a, b) => dir * (cmp[sort.col](a, b) || byName(a, b)));
    }, [pool, q, type, group, map, sort, groupSize]);

    // A filter or sort change starts the list from the top again.
    useEffect(() => setLimit(PAGE), [q, type, group, map, withManual, sort]);

    const pickedIds = useMemo(() => pool.filter((d) => picked.has(d.id)).map((d) => d.id), [pool, picked]);
    const shownPicked = useMemo(() => shown.filter((d) => picked.has(d.id)).length, [shown, picked]);
    const allShown = shown.length > 0 && shownPicked === shown.length;

    const toggle = (id: number) =>
        setPicked((prev) => {
            const next = new Set(prev);
            if (!next.delete(id)) next.add(id);
            return next;
        });
    const setMany = (ids: number[], on: boolean) =>
        setPicked((prev) => {
            const next = new Set(prev);
            for (const id of ids) {
                if (on) next.add(id);
                else next.delete(id);
            }
            return next;
        });
    const groupIds = (key: string) => pool.filter((d) => d.group?.key === key).map((d) => d.id);

    function moveOne(d: UnsitedDevice, siteId: number) {
        move.mutate(
            { siteId, deviceIds: [d.id] },
            {
                onSuccess: () => pushToast({ title: `Moved ${name(d)} to ${siteName.get(siteId) ?? 'the site'}`, tone: 'up' }),
                onError: (err) => pushToast({ title: 'Couldn\'t move the device', detail: validationMessage(err), tone: 'down' }),
            },
        );
    }

    function onSort(col: SortCol) {
        setSort((s) => (s.col === col ? { col, dir: s.dir === 'asc' ? 'desc' : 'asc' } : { col, dir: 'asc' }));
    }

    if (!isAdmin) {
        return (
            <div className={card}>
                <p className="text-sm text-white/70">Only admins can see the devices without a site.</p>
            </div>
        );
    }
    if (isLoading) return <p className="text-xs text-white/45">Loading devices…</p>;
    if (isError) return <p className="text-xs text-rose-300">Couldn't load the devices without a site.</p>;
    if (!devices?.length) {
        return (
            <div className={card}>
                <p className="text-sm text-white/70">Every device is at a site.</p>
            </div>
        );
    }

    // "Tick all N" goes on the first row of each grouping on this page.
    const offered = new Set<string>();
    const sortProps = { sort, onSort };

    return (
        <div className="space-y-4">
            <p className="max-w-3xl text-sm text-white/60">
                Devices at no site. Site health still groups them, by the router they're behind or else their address range, so ticking a whole group is
                usually the quickest way to place them.
            </p>

            <div className="flex flex-wrap items-end gap-3">
                <label className="flex w-64 flex-col gap-1 text-xs text-white/55">
                    Search
                    <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Name, address or map" className={field} />
                </label>
                <label className="flex w-36 flex-col gap-1 text-xs text-white/55">
                    Type
                    <select value={type} onChange={(e) => setType(e.target.value)} className={field}>
                        <option value="">All types</option>
                        {['router', 'switch', 'ap', 'server', 'unknown'].map((t) => <option key={t} value={t}>{TYPE_LABEL[t]}</option>)}
                    </select>
                </label>
                <label className="flex w-72 flex-col gap-1 text-xs text-white/55">
                    Site health groups it with
                    <select value={group} onChange={(e) => setGroup(e.target.value)} className={field}>
                        <option value="">Any grouping</option>
                        <option value="none">On its own</option>
                        {groupOptions.map(([key, title]) => <option key={key} value={key}>{title} ({groupSize.get(key)})</option>)}
                    </select>
                </label>
                <label className="flex w-48 flex-col gap-1 text-xs text-white/55">
                    Maps
                    <select value={map} onChange={(e) => setMap(e.target.value)} className={field}>
                        <option value="">Any map</option>
                        <option value="none">Not on a map ({noMapCount})</option>
                        {mapOptions.map(([id, n]) => <option key={id} value={String(id)}>{n}</option>)}
                    </select>
                </label>
                {manualCount > 0 && (
                    <label className="flex h-10 items-center gap-2 text-sm text-white/70">
                        <input type="checkbox" checked={withManual} onChange={(e) => setWithManual(e.target.checked)} className="h-4 w-4 accent-emerald-500" />
                        Include {manualCount} taken off a site by hand
                    </label>
                )}
            </div>

            {pickedIds.length > 0 && (
                <BulkBar deviceIds={pickedIds} hidden={pickedIds.length - shownPicked} onDone={() => setPicked(new Set())} />
            )}

            <div className="overflow-x-auto rounded-2xl ring-1 ring-white/[0.08]">
                <table className="w-full min-w-[1040px] border-separate border-spacing-0 bg-white/[0.02]">
                    <thead>
                        <tr className="[&>th]:border-b [&>th]:border-white/10">
                            <th scope="col" className={`${th} w-10`}>
                                <PickBox
                                    checked={allShown}
                                    mixed={shownPicked > 0 && !allShown}
                                    onChange={() => setMany(shown.map((d) => d.id), !allShown)}
                                    label={allShown ? 'Untick every device that matches' : 'Tick every device that matches'}
                                />
                            </th>
                            <SortTh col="device" width="w-[21%]" {...sortProps}>Device</SortTh>
                            <SortTh col="address" width="w-[11%]" {...sortProps}>Address</SortTh>
                            <SortTh col="type" width="w-[8%]" {...sortProps}>Type</SortTh>
                            <SortTh col="status" width="w-[8%]" {...sortProps}>Status</SortTh>
                            <SortTh col="group" width="w-[26%]" {...sortProps}>Site health groups it with</SortTh>
                            <SortTh col="maps" width="w-[22%]" {...sortProps}>Maps</SortTh>
                        </tr>
                    </thead>
                    <tbody>
                        {shown.slice(0, limit).map((d) => {
                            const g = d.group;
                            const size = g ? groupSize.get(g.key) ?? 0 : 0;
                            let tickAll: { ids: number[]; on: boolean } | null = null;
                            if (g && size > 1 && !offered.has(g.key)) {
                                offered.add(g.key);
                                const ids = groupIds(g.key);
                                tickAll = { ids, on: !ids.every((id) => picked.has(id)) };
                            }
                            return (
                                <tr
                                    key={d.id}
                                    className={`[&>td]:border-b [&>td]:border-white/[0.05] last:[&>td]:border-b-0 hover:bg-white/[0.02] ${picked.has(d.id) ? 'bg-emerald-500/[0.05]' : ''}`}
                                >
                                    <td className={td}>
                                        <PickBox checked={picked.has(d.id)} onChange={() => toggle(d.id)} label={`Tick ${name(d)}`} />
                                    </td>
                                    <td className={td}>
                                        <button type="button" onClick={() => openDevicePage(d.id)} className="text-left font-semibold text-white hover:text-emerald-300">
                                            {name(d)}
                                        </button>
                                        {d.manual && <div className="text-xs text-amber-300/90">Taken off a site by hand</div>}
                                    </td>
                                    <td className={`${td} font-mono text-xs`}>{d.mgmt_ip}</td>
                                    <td className={td}>{TYPE_LABEL[d.device_type] ?? d.device_type}</td>
                                    <td className={td}>
                                        {d.paused ? (
                                            <span className="inline-flex items-center gap-1.5 rounded-full bg-slate-300/10 px-2 py-0.5 text-xs text-slate-200">
                                                <StatusDot status={d.status} paused pausedAt={d.paused_at} /> Paused
                                            </span>
                                        ) : (
                                            <span className={`rounded-full px-2 py-0.5 text-xs ${STATUS_TONE[d.status] ?? STATUS_TONE.unknown}`}>{STATUS_LABEL[d.status] ?? d.status}</span>
                                        )}
                                    </td>
                                    <td className={td}>
                                        <GroupCell d={d} size={size} siteName={siteName} onMove={(siteId) => moveOne(d, siteId)} moving={move.isPending} />
                                        {tickAll && (
                                            <button type="button" onClick={() => setMany(tickAll.ids, tickAll.on)} className="mt-1 text-xs text-emerald-300 hover:text-emerald-200">
                                                {tickAll.on ? `Tick all ${tickAll.ids.length} in this group` : `Untick all ${tickAll.ids.length}`}
                                            </button>
                                        )}
                                    </td>
                                    <td className={td}>
                                        {d.maps.length ? (
                                            <div className="flex flex-wrap gap-1">
                                                {d.maps.slice(0, 3).map((m) => (
                                                    <button
                                                        key={m.id}
                                                        type="button"
                                                        onClick={() => navigateTo(mapPath(m.id, m.name))}
                                                        className="rounded-full bg-white/[0.06] px-2 py-0.5 text-xs text-white/85 ring-1 ring-white/10 hover:text-emerald-300"
                                                    >
                                                        {m.name}
                                                    </button>
                                                ))}
                                                {d.maps.length > 3 && (
                                                    <span className="px-1 py-0.5 text-xs text-white/55" title={d.maps.slice(3).map((m) => m.name).join(', ')}>
                                                        +{d.maps.length - 3} more
                                                    </span>
                                                )}
                                            </div>
                                        ) : (
                                            <span className="text-xs text-amber-300/90">Not on a map</span>
                                        )}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
                {!shown.length && <p className="p-4 text-xs text-white/45">No device matches.</p>}
            </div>

            {shown.length > 0 && (
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <span className="text-xs text-white/55">
                        Showing {Math.min(limit, shown.length)} of {shown.length}
                    </span>
                    {shown.length > limit && (
                        <button type="button" onClick={() => setLimit((n) => n + PAGE)} className={quietBtn}>
                            Show {Math.min(PAGE, shown.length - limit)} more
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}

/** A grouping's name for the filter list. */
function groupTitle(d: UnsitedDevice, siteName: Map<number, string>): string {
    const g = d.group!;
    if (g.kind === 'router') return `Behind ${g.label}`;
    if (g.kind === 'block') return `Address range ${g.label}`;
    return `Leans to ${siteName.get(g.site_id ?? 0) ?? g.label}`;
}

function GroupCell({
    d,
    size,
    siteName,
    onMove,
    moving,
}: {
    d: UnsitedDevice;
    size: number;
    siteName: Map<number, string>;
    onMove: (siteId: number) => void;
    moving: boolean;
}) {
    const g = d.group;
    if (!g || (g.kind === 'block' && size <= 1)) {
        return <span className="text-white/55">On its own: no router above it, and nothing else shares its address range</span>;
    }
    if (g.kind === 'site' && g.site_id !== null) {
        const site = siteName.get(g.site_id) ?? g.label;
        return (
            <div>
                <span className="text-white/80">{g.via === 'block' ? `Most of ${d.block ?? 'its address range'} is at ${site}` : `Behind a device at ${site}`}</span>
                <div className="text-xs">
                    <button type="button" disabled={moving} onClick={() => onMove(g.site_id!)} className="text-emerald-300 hover:text-emerald-200 disabled:opacity-40">
                        Move to {site}
                    </button>
                </div>
            </div>
        );
    }
    if (g.kind === 'router') {
        const self = g.key === `router:${d.id}`;
        return (
            <div>
                {self && size <= 1 ? (
                    <span className="text-white/55">A router with nothing at no site behind it</span>
                ) : self ? (
                    <span>
                        Its own group: <span className="text-white">{size - 1 === 1 ? '1 device is' : `${size - 1} devices are`}</span> behind it
                    </span>
                ) : (
                    <span>
                        Behind <span className="text-white">{g.label}</span>
                    </span>
                )}
                {d.block && <div className="font-mono text-xs text-white/50">{d.block}</div>}
            </div>
        );
    }
    return (
        <span>
            Address range <span className="font-mono text-white">{g.label}</span>
        </span>
    );
}

function SortTh({
    col,
    width,
    sort,
    onSort,
    children,
}: {
    col: SortCol;
    width: string;
    sort: Sort;
    onSort: (col: SortCol) => void;
    children: React.ReactNode;
}) {
    const active = sort.col === col;
    const Icon = active && sort.dir === 'desc' ? CaretDown : CaretUp;
    return (
        <th scope="col" className={`${th} ${width}`} aria-sort={active ? (sort.dir === 'asc' ? 'ascending' : 'descending') : 'none'}>
            <button type="button" onClick={() => onSort(col)} className={`inline-flex items-center gap-1 uppercase tracking-wider hover:text-white ${active ? 'text-white' : ''}`}>
                {children}
                <Icon weight="bold" className={`h-3 w-3 ${active ? '' : 'opacity-0'}`} aria-hidden="true" />
            </button>
        </th>
    );
}

function PickBox({ checked, mixed = false, onChange, label }: { checked: boolean; mixed?: boolean; onChange: () => void; label: string }) {
    const ref = useRef<HTMLInputElement>(null);
    useEffect(() => {
        if (ref.current) ref.current.indeterminate = mixed;
    }, [mixed]);
    return <input ref={ref} type="checkbox" checked={checked} onChange={onChange} aria-label={label} className="h-4 w-4 cursor-pointer accent-emerald-500 [color-scheme:dark]" />;
}

/** What to do with the ticked devices: put them at a site, or make a new site from them. */
function BulkBar({ deviceIds, hidden, onDone }: { deviceIds: number[]; hidden: number; onDone: () => void }) {
    const { data: sites } = useSitesPage();
    const { data: kinds } = useSiteKinds();
    const move = useMoveDevicesToSite();
    const save = useSaveSite();
    const [siteId, setSiteId] = useState('');
    const [creating, setCreating] = useState(false);
    const [newName, setNewName] = useState('');
    const [kind, setKind] = useState('other');
    const n = deviceIds.length;
    const busy = move.isPending || save.isPending;
    const fail = (err: unknown) => pushToast({ title: 'Couldn\'t place the devices', detail: validationMessage(err), tone: 'down' });

    function moveTo(id: number, label: string, then?: () => void) {
        move.mutate(
            { siteId: id, deviceIds },
            {
                onSuccess: (assigned) => {
                    pushToast({ title: `Put ${assigned} ${assigned === 1 ? 'device' : 'devices'} at ${label}`, tone: 'up' });
                    onDone();
                    then?.();
                },
                onError: fail,
            },
        );
    }

    function createSite(e: React.FormEvent) {
        e.preventDefault();
        const name = newName.trim();
        if (!name) return;
        save.mutate({ name, kind }, { onSuccess: (site) => moveTo(site.id, site.name, () => openSites({ page: 'site', id: site.id })), onError: fail });
    }

    return (
        <section aria-label="Ticked devices" className="space-y-3 rounded-2xl bg-emerald-500/[0.07] px-4 py-3 ring-1 ring-emerald-400/20">
            <div className="flex flex-wrap items-center gap-3">
                <p className="text-sm font-semibold text-white">
                    {n} {n === 1 ? 'device' : 'devices'} ticked
                    {hidden > 0 && <span className="ml-1 text-xs font-normal text-white/55">({hidden} not shown by the filters)</span>}
                </p>
                <label className="flex items-center gap-2 text-xs text-white/55">
                    Put {n === 1 ? 'it' : 'them'} at
                    <select value={siteId} onChange={(e) => setSiteId(e.target.value)} className={`${field} w-56 py-1.5`}>
                        <option value="" disabled>Choose a site</option>
                        {sites?.map((s) => <option key={s.id} value={String(s.id)}>{s.name}</option>)}
                    </select>
                </label>
                <button
                    type="button"
                    disabled={!siteId || busy}
                    onClick={() => moveTo(Number(siteId), sites?.find((s) => s.id === Number(siteId))?.name ?? 'the site')}
                    className={primaryBtn}
                >
                    {move.isPending && !creating ? 'Moving…' : 'Move'}
                </button>
                <span className="text-xs text-white/45">or</span>
                <button type="button" onClick={() => setCreating((c) => !c)} aria-expanded={creating} className={quietBtn}>
                    New site from these
                </button>
                <button type="button" onClick={onDone} className={`${quietBtn} ml-auto`}>Clear</button>
            </div>
            {creating && (
                <form onSubmit={createSite} className="flex flex-wrap items-end gap-3">
                    <label className="flex min-w-60 flex-1 flex-col gap-1 text-xs text-white/55">
                        Name
                        <input autoFocus value={newName} onChange={(e) => setNewName(e.target.value)} className={field} placeholder="Where are they?" maxLength={255} />
                    </label>
                    <label className="flex w-48 flex-col gap-1 text-xs text-white/55">
                        Kind
                        <select value={kind} onChange={(e) => setKind(e.target.value)} className={field}>
                            {kinds?.map((k) => <option key={k.key} value={k.key}>{k.label}</option>)}
                        </select>
                    </label>
                    <button type="submit" disabled={!newName.trim() || busy} className={primaryBtn}>
                        {busy ? 'Creating…' : `Create and add ${n}`}
                    </button>
                </form>
            )}
        </section>
    );
}
