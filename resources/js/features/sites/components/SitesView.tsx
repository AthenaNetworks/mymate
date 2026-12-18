import { useMemo, useState } from 'react';
import { Buildings, Plus } from '@phosphor-icons/react';
import { useIsAdmin } from '../../auth/api/auth';
import { pushToast } from '../../../lib/toast';
import { validationMessage } from '../../../lib/apiClient';
import { kindLabel, SOURCE_LABEL, useSaveSite, useSiteKinds, useSitesPage, useSiteSuggestions, type SiteRow, type SiteSource } from '../api/sites';
import { card, field, openSites, primaryBtn, quietBtn, td, th, useSitesRoute } from '../lib/ui';
import { SiteSuggestionsList } from './SiteSuggestionsList';
import { SitePage } from './SitePage';

/**
 * The Sites page: the places devices are at. A site gives its devices one location on the
 * geo map, and Site health compares each device with the others at its site.
 * /sites lists them, /sites/suggested offers new ones from the groupings Site health already
 * makes, and /sites/{id} is one site.
 */
export function SitesView() {
    const route = useSitesRoute();
    if (route.page === 'site') return <SitePage siteId={route.id} />;

    return (
        <div className="h-full overflow-y-auto p-6 lg:p-8">
            <div className="animate-rise mx-auto max-w-6xl space-y-5">
                <Header />
                <Tabs current={route.page} />
                {route.page === 'suggested' ? <SiteSuggestionsList /> : <SitesList />}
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
                            The places your devices are at. A site places its devices on the geo map, and Site health compares each device with the others there.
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

function Tabs({ current }: { current: 'list' | 'suggested' }) {
    const isAdmin = useIsAdmin();
    const { data: sites } = useSitesPage();
    const { data: suggestions } = useSiteSuggestions(isAdmin);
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

function SitesList() {
    const isAdmin = useIsAdmin();
    const { data: sites, isLoading } = useSitesPage();
    const { data: kinds } = useSiteKinds();
    const { data: suggestions } = useSiteSuggestions(isAdmin);
    const [q, setQ] = useState('');
    const [kind, setKind] = useState('');

    const shown = useMemo(() => {
        const needle = q.trim().toLowerCase();
        return (sites ?? []).filter(
            (s) =>
                (!kind || s.kind === kind) &&
                (!needle || [s.name, s.address, s.external_ref, ...(s.blocks ?? [])].some((v) => v?.toLowerCase().includes(needle))),
        );
    }, [sites, q, kind]);

    const waiting = suggestions?.filter((s) => s.found_by !== 'site').length ?? 0;

    return (
        <div className="space-y-4">
            {isAdmin && waiting > 0 && (
                <section className="flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-emerald-500/[0.07] px-5 py-4 ring-1 ring-emerald-400/20">
                    <div>
                        <p className="text-sm font-semibold text-white">
                            {waiting} {waiting === 1 ? 'place' : 'places'} found from your routers and address ranges
                        </p>
                        <p className="text-xs text-white/55">Site health already groups devices this way. Turn the real places into sites and name them.</p>
                    </div>
                    <button type="button" onClick={() => openSites({ page: 'suggested' })} className={quietBtn}>Review suggestions</button>
                </section>
            )}

            <div className="flex flex-wrap items-end gap-3">
                <label className="flex w-72 flex-col gap-1 text-xs text-white/55">
                    Search
                    <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Name, address, reference or 10.4.x" className={field} />
                </label>
                <label className="flex w-48 flex-col gap-1 text-xs text-white/55">
                    Kind
                    <select value={kind} onChange={(e) => setKind(e.target.value)} className={field}>
                        <option value="">All kinds</option>
                        {kinds?.map((k) => <option key={k.key} value={k.key}>{k.label}</option>)}
                    </select>
                </label>
            </div>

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
                                <th scope="col" className={`${th} w-[32%]`}>Site</th>
                                <th scope="col" className={`${th} w-[13%]`}>Kind</th>
                                <th scope="col" className={`${th} w-[9%] text-right`}>Devices</th>
                                <th scope="col" className={`${th} w-[8%] text-right`}>Down</th>
                                <th scope="col" className={`${th} w-[18%]`}>Location</th>
                                <th scope="col" className={`${th} w-[20%]`}>How devices got here</th>
                            </tr>
                        </thead>
                        <tbody>
                            {shown.map((s) => (
                                <tr key={s.id} className="[&>td]:border-b [&>td]:border-white/[0.05] last:[&>td]:border-b-0 hover:bg-white/[0.02]">
                                    <td className={td}>
                                        <button type="button" onClick={() => openSites({ page: 'site', id: s.id })} className="text-left font-semibold text-white hover:text-emerald-300">
                                            {s.name}
                                        </button>
                                        {!!s.blocks?.length && <div className="font-mono text-xs text-white/45">{s.blocks.join(', ')}</div>}
                                    </td>
                                    <td className={td}>{kindLabel(kinds, s.kind)}</td>
                                    <td className={`${td} text-right tabular-nums`}>{s.device_count ?? 0}</td>
                                    <td className={`${td} text-right tabular-nums ${s.devices_down ? 'text-rose-300' : 'text-white/45'}`}>{s.devices_down ?? 0}</td>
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
