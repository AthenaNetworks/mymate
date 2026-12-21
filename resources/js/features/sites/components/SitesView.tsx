import { useEffect, useMemo, useRef, useState } from 'react';
import { Buildings, Plus } from '@phosphor-icons/react';
import { useIsAdmin } from '../../auth/api/auth';
import { pushToast } from '../../../lib/toast';
import { validationMessage } from '../../../lib/apiClient';
import { kindLabel, SOURCE_LABEL, useSaveSite, useSetSitesKind, useSiteKinds, useSitesPage, useSiteSuggestions, useUnsitedDevices, type SiteRow, type SiteSource } from '../api/sites';
import { card, field, openSites, primaryBtn, quietBtn, td, th, useSitesRoute } from '../lib/ui';
import { SiteSuggestionsList } from './SiteSuggestionsList';
import { SitePage } from './SitePage';
import { SortTh, type Sort } from './SortTh';
import { UnsitedDevicesList } from './UnsitedDevicesList';

/**
 * The Sites page: the places devices are at. A site gives its devices one location on the
 * geo map. /sites lists them, /sites/suggested offers new ones from the devices behind each
 * router, then the address range they share, /sites/unsited lists the devices at no site, and /sites/{id} is one site.
 */
export function SitesView() {
    const route = useSitesRoute();
    if (route.page === 'site') return <SitePage siteId={route.id} />;

    return (
        <div className="h-full overflow-y-auto p-6 lg:p-8">
            <div className="animate-rise space-y-5">
                <Header />
                <Tabs current={route.page} />
                {route.page === 'suggested' ? <SiteSuggestionsList /> : route.page === 'unsited' ? <UnsitedDevicesList /> : <SitesList />}
            </div>
        </div>
    );
}

function Header() {
    const isAdmin = useIsAdmin();
    const [adding, setAdding] = useState(false);
    return (
        <>
            <header className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex items-center gap-3">
                    <span className="grid h-9 w-9 place-items-center rounded-xl bg-emerald-500/15 text-emerald-300 ring-1 ring-emerald-400/20">
                        <Buildings weight="light" className="h-5 w-5" />
                    </span>
                    <div>
                        <h1 className="text-base font-bold tracking-tight text-white">Sites</h1>
                        <p className="text-xs text-white/45">
                            The places your devices are at. A site places its devices on the geo map and groups them in one place.
                        </p>
                    </div>
                </div>
                {isAdmin && !adding && (
                    <button type="button" onClick={() => setAdding(true)} className={primaryBtn}>
                        <Plus weight="bold" className="h-4 w-4" /> New site
                    </button>
                )}
            </header>
            {adding && <NewSiteForm onDone={() => setAdding(false)} />}
        </>
    );
}

function NewSiteForm({ onDone }: { onDone: () => void }) {
    const { data: kinds } = useSiteKinds();
    const save = useSaveSite();
    const [name, setName] = useState('');
    const [kind, setKind] = useState('other');

    function submit(e: React.FormEvent) {
        e.preventDefault();
        if (!name.trim()) return;
        save.mutate(
            { name: name.trim(), kind },
            {
                onSuccess: (site) => {
                    onDone();
                    openSites({ page: 'site', id: site.id });
                },
                onError: (err) => pushToast({ title: 'Couldn\'t create the site', detail: validationMessage(err), tone: 'down' }),
            },
        );
    }

    return (
        <form onSubmit={submit} className={`${card} flex flex-wrap items-end gap-3`}>
            <label className="flex min-w-60 flex-1 flex-col gap-1 text-xs text-white/55">
                Name
                <input autoFocus value={name} onChange={(e) => setName(e.target.value)} className={field} placeholder="Where is it?" maxLength={255} />
            </label>
            <label className="flex w-48 flex-col gap-1 text-xs text-white/55">
                Kind
                <select value={kind} onChange={(e) => setKind(e.target.value)} className={field}>
                    {kinds?.map((k) => <option key={k.key} value={k.key}>{k.label}</option>)}
                </select>
            </label>
            <div className="flex gap-2">
                <button type="button" onClick={onDone} className={quietBtn}>Cancel</button>
                <button type="submit" disabled={!name.trim() || save.isPending} className={primaryBtn}>Create and add devices</button>
            </div>
        </form>
    );
}

function Tabs({ current }: { current: 'list' | 'suggested' | 'unsited' }) {
    const isAdmin = useIsAdmin();
    const { data: sites } = useSitesPage();
    const { data: suggestions } = useSiteSuggestions(isAdmin);
    const { data: unsited } = useUnsitedDevices(isAdmin);
    const tab = (active: boolean) =>
        `-mb-px border-b-2 px-3 py-2 text-sm transition ${active ? 'border-emerald-400 font-semibold text-white' : 'border-transparent text-white/60 hover:text-white'}`;
    return (
        <nav aria-label="Sites sections" className="flex gap-1 border-b border-white/10">
            <button type="button" aria-current={current === 'list' ? 'page' : undefined} onClick={() => openSites()} className={tab(current === 'list')}>
                Sites <span className="text-white/45">{sites?.length ?? ''}</span>
            </button>
            {isAdmin && (
                <button type="button" aria-current={current === 'suggested' ? 'page' : undefined} onClick={() => openSites({ page: 'suggested' })} className={tab(current === 'suggested')}>
                    Suggested{' '}
                    {suggestions !== undefined && (
                        <span className="ml-1 rounded-full bg-emerald-500/15 px-2 py-0.5 text-xs text-emerald-300">{suggestions.length}</span>
                    )}
                </button>
            )}
            {isAdmin && (
                <button type="button" aria-current={current === 'unsited' ? 'page' : undefined} onClick={() => openSites({ page: 'unsited' })} className={tab(current === 'unsited')}>
                    Devices without a site <span className="text-white/45">{unsited ? unsited.filter((d) => !d.manual).length : ''}</span>
                </button>
            )}
        </nav>
    );
}

function madeFrom(sources: SiteRow['sources']): string {
    const entries = Object.entries(sources ?? {}).filter(([, n]) => n) as [SiteSource | 'unknown', number][];
    if (!entries.length) return '';
    entries.sort((a, b) => b[1] - a[1]);
    if (entries.length === 1) return entries[0][0] === 'unknown' ? '' : SOURCE_LABEL[entries[0][0] as SiteSource];
    return entries.map(([s, n]) => `${n} ${s === 'unknown' ? 'other' : SOURCE_LABEL[s as SiteSource].toLowerCase()}`).join(', ');
}

type SiteCol = 'site' | 'kind' | 'devices' | 'down' | 'location' | 'made';

/** The columns where the most is the interesting end, so the first click puts it on top. */
const MOST_FIRST: SiteCol[] = ['devices', 'down'];

const compareText = (a: string, b: string) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' });

/** Sites with an address, then on the map without one, then an address but no point, then neither. */
function locationRank(s: SiteRow): number {
    const point = s.latitude !== null && s.longitude !== null;
    return point ? (s.address ? 0 : 1) : s.address ? 2 : 3;
}

function sortSites(rows: SiteRow[], { col, dir }: Sort<SiteCol>, kinds: Parameters<typeof kindLabel>[0]): SiteRow[] {
    const compare: Record<SiteCol, (a: SiteRow, b: SiteRow) => number> = {
        site: (a, b) => compareText(a.name, b.name),
        kind: (a, b) => compareText(kindLabel(kinds, a.kind), kindLabel(kinds, b.kind)),
        devices: (a, b) => (a.device_count ?? 0) - (b.device_count ?? 0),
        down: (a, b) => (a.devices_down ?? 0) - (b.devices_down ?? 0) || (a.devices_paused ?? 0) - (b.devices_paused ?? 0),
        location: (a, b) => locationRank(a) - locationRank(b) || compareText(a.address ?? '', b.address ?? ''),
        made: (a, b) => compareText(madeFrom(a.sources), madeFrom(b.sources)),
    };
    const sign = dir === 'asc' ? 1 : -1;
    // Sites with nothing in this column stay at the bottom either way round.
    const blank = (s: SiteRow) => (col === 'made' && madeFrom(s.sources) === '' ? 1 : 0);
    return [...rows].sort((a, b) => blank(a) - blank(b) || sign * compare[col](a, b) || compareText(a.name, b.name) || a.id - b.id);
}

function SitesList() {
    const isAdmin = useIsAdmin();
    const { data: sites, isLoading } = useSitesPage();
    const { data: kinds } = useSiteKinds();
    const { data: suggestions } = useSiteSuggestions(isAdmin);
    const [q, setQ] = useState('');
    const [kind, setKind] = useState('');
    const [sort, setSort] = useState<Sort<SiteCol>>({ col: 'site', dir: 'asc' });
    const onSort = (col: SiteCol) =>
        setSort((s) => (s.col === col ? { col, dir: s.dir === 'asc' ? 'desc' : 'asc' } : { col, dir: MOST_FIRST.includes(col) ? 'desc' : 'asc' }));
    const sortProps = { sort, onSort };

    const shown = useMemo(() => {
        const needle = q.trim().toLowerCase();
        const rows = (sites ?? []).filter(
            (s) =>
                (!kind || s.kind === kind) &&
                (!needle || [s.name, s.address, s.external_ref, ...(s.blocks ?? []), ...(s.ranges ?? []).map((r) => r.cidr)].some((v) => v?.toLowerCase().includes(needle))),
        );
        return sortSites(rows, sort, kinds);
    }, [sites, q, kind, sort, kinds]);

    const waiting = suggestions?.filter((s) => s.found_by !== 'site').length ?? 0;

    // Admins tick sites to change their kind at once. Ticks survive filtering, so a search can
    // narrow the list and add to what's already ticked; sites that went away drop out.
    const [picked, setPicked] = useState<Set<number>>(() => new Set());
    const pickedIds = useMemo(() => (sites ?? []).filter((s) => picked.has(s.id)).map((s) => s.id), [sites, picked]);
    const shownPicked = shown.filter((s) => picked.has(s.id)).length;
    const allShown = shown.length > 0 && shownPicked === shown.length;
    const toggle = (id: number) =>
        setPicked((prev) => {
            const next = new Set(prev);
            if (!next.delete(id)) next.add(id);
            return next;
        });
    const toggleShown = () =>
        setPicked((prev) => {
            const next = new Set(prev);
            for (const s of shown) {
                if (allShown) next.delete(s.id);
                else next.add(s.id);
            }
            return next;
        });

    return (
        <div className="space-y-4">
            {isAdmin && waiting > 0 && (
                <section className="flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-emerald-500/[0.07] px-5 py-4 ring-1 ring-emerald-400/20">
                    <div>
                        <p className="text-sm font-semibold text-white">
                            {waiting} {waiting === 1 ? 'place' : 'places'} found from your routers and address ranges
                        </p>
                        <p className="text-xs text-white/55">The devices behind each router, then the address range they share. Turn the real places into sites and name them.</p>
                    </div>
                    <button type="button" onClick={() => openSites({ page: 'suggested' })} className={quietBtn}>Review suggestions</button>
                </section>
            )}

            <div className="flex flex-wrap items-end gap-3">
                <label className="flex w-72 flex-col gap-1 text-xs text-white/55">
                    Search
                    <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Name, address, reference or 10.20.x" className={field} />
                </label>
                <label className="flex w-48 flex-col gap-1 text-xs text-white/55">
                    Kind
                    <select value={kind} onChange={(e) => setKind(e.target.value)} className={field}>
                        <option value="">All kinds</option>
                        {kinds?.map((k) => <option key={k.key} value={k.key}>{k.label}</option>)}
                    </select>
                </label>
            </div>

            {isAdmin && pickedIds.length > 0 && (
                <BulkKindBar siteIds={pickedIds} hidden={pickedIds.length - shownPicked} onClear={() => setPicked(new Set())} />
            )}

            {isLoading ? (
                <p className="text-xs text-white/45">Loading sites…</p>
            ) : !sites?.length ? (
                <div className={card}>
                    <p className="text-sm text-white/70">No sites yet.</p>
                    <p className="mt-1 text-xs text-white/45">
                        {isAdmin ? 'Create one, review the suggestions, or import a CSV with mymate:sites:import.' : 'An admin can create sites.'}
                    </p>
                </div>
            ) : (
                <div className="overflow-x-auto rounded-2xl ring-1 ring-white/[0.08]">
                    <table className="w-full min-w-[760px] border-separate border-spacing-0 bg-white/[0.02]">
                        <thead>
                            <tr className="[&>th]:border-b [&>th]:border-white/10">
                                {isAdmin && (
                                    <th scope="col" className={`${th} w-10`}>
                                        <PickBox
                                            checked={allShown}
                                            mixed={shownPicked > 0 && !allShown}
                                            onChange={toggleShown}
                                            label={allShown ? 'Untick every site shown' : 'Tick every site shown'}
                                        />
                                    </th>
                                )}
                                <SortTh col="site" width="w-[32%]" {...sortProps}>Site</SortTh>
                                <SortTh col="kind" width="w-[13%]" {...sortProps}>Kind</SortTh>
                                <SortTh col="devices" width="w-[9%]" right {...sortProps}>Devices</SortTh>
                                <SortTh col="down" width="w-[8%]" right {...sortProps}>Down</SortTh>
                                <SortTh col="location" width="w-[18%]" {...sortProps}>Location</SortTh>
                                <SortTh col="made" width="w-[20%]" {...sortProps}>How devices got here</SortTh>
                            </tr>
                        </thead>
                        <tbody>
                            {shown.map((s) => (
                                <tr
                                    key={s.id}
                                    className={`[&>td]:border-b [&>td]:border-white/[0.05] last:[&>td]:border-b-0 hover:bg-white/[0.02] ${picked.has(s.id) ? 'bg-emerald-500/[0.05]' : ''}`}
                                >
                                    {isAdmin && (
                                        <td className={td}>
                                            <PickBox checked={picked.has(s.id)} onChange={() => toggle(s.id)} label={`Tick ${s.name}`} />
                                        </td>
                                    )}
                                    <td className={td}>
                                        <button type="button" onClick={() => openSites({ page: 'site', id: s.id })} className="text-left font-semibold text-white hover:text-emerald-300">
                                            {s.name}
                                        </button>
                                        {!!s.ranges?.length && (
                                            <div className="font-mono text-xs text-emerald-300/70" title="Discovery ranges: devices added from these are put here">
                                                {s.ranges.map((r) => r.cidr).join(', ')}
                                            </div>
                                        )}
                                        {!!s.blocks?.length && <div className="font-mono text-xs text-white/45" title="Where this site's devices are, from their addresses">{s.blocks.join(', ')}</div>}
                                    </td>
                                    <td className={td}>{kindLabel(kinds, s.kind)}</td>
                                    <td className={`${td} text-right tabular-nums`}>{s.device_count ?? 0}</td>
                                    <td
                                        className={`${td} text-right tabular-nums ${s.devices_down ? 'text-rose-300' : 'text-white/45'}`}
                                        title={s.devices_paused ? `${s.devices_paused} paused, not counted` : undefined}
                                    >
                                        {s.devices_down ?? 0}
                                        {!!s.devices_paused && <span className="ml-1 text-[11px] text-white/40">+{s.devices_paused} paused</span>}
                                    </td>
                                    <td className={td}>
                                        {s.latitude !== null && s.longitude !== null ? (
                                            <span>{s.address || 'On the map'}</span>
                                        ) : s.address ? (
                                            <span>{s.address} <span className="text-amber-300/90">· no point</span></span>
                                        ) : (
                                            <span className="text-amber-300/90">No location</span>
                                        )}
                                    </td>
                                    <td className={`${td} text-white/60`}>{madeFrom(s.sources)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    {!shown.length && <p className="p-4 text-xs text-white/45">No site matches.</p>}
                </div>
            )}
        </div>
    );
}

function PickBox({ checked, mixed = false, onChange, label }: { checked: boolean; mixed?: boolean; onChange: () => void; label: string }) {
    const ref = useRef<HTMLInputElement>(null);
    useEffect(() => {
        if (ref.current) ref.current.indeterminate = mixed;
    }, [mixed]);
    return (
        <input
            ref={ref}
            type="checkbox"
            checked={checked}
            onChange={onChange}
            aria-label={label}
            className="h-4 w-4 cursor-pointer rounded accent-emerald-500 [color-scheme:dark]"
        />
    );
}

/** What to do with the ticked sites: for now, give them all one kind. */
function BulkKindBar({ siteIds, hidden, onClear }: { siteIds: number[]; hidden: number; onClear: () => void }) {
    const { data: kinds } = useSiteKinds();
    const setKind = useSetSitesKind();
    const [kind, setKindKey] = useState('');
    const n = siteIds.length;

    function apply() {
        if (!kind) return;
        setKind.mutate(
            { siteIds, kind },
            {
                onSuccess: (updated) => {
                    pushToast({ title: `${updated} ${updated === 1 ? 'site is' : 'sites are'} now ${kindLabel(kinds, kind)}`, tone: 'up' });
                    setKindKey('');
                    onClear();
                },
                onError: (err) => pushToast({ title: 'Couldn\'t change the kind', detail: validationMessage(err), tone: 'down' }),
            },
        );
    }

    return (
        <section
            aria-label="Ticked sites"
            className="flex flex-wrap items-center gap-3 rounded-2xl bg-emerald-500/[0.07] px-4 py-3 ring-1 ring-emerald-400/20"
        >
            <p className="text-sm font-semibold text-white">
                {n} {n === 1 ? 'site' : 'sites'} ticked
                {hidden > 0 && <span className="ml-1 text-xs font-normal text-white/55">({hidden} not shown by the search)</span>}
            </p>
            <label className="flex items-center gap-2 text-xs text-white/55">
                Change kind to
                <select value={kind} onChange={(e) => setKindKey(e.target.value)} className={`${field} w-44 py-1.5`}>
                    <option value="" disabled>Choose a kind</option>
                    {kinds?.map((k) => <option key={k.key} value={k.key}>{k.label}</option>)}
                </select>
            </label>
            <button type="button" onClick={apply} disabled={!kind || setKind.isPending} className={primaryBtn}>
                {setKind.isPending ? 'Saving…' : 'Apply'}
            </button>
            <button type="button" onClick={onClear} className={`${quietBtn} ml-auto`}>Clear</button>
        </section>
    );
}
