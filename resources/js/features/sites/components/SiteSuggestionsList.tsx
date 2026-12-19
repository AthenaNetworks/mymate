import { Fragment, useMemo, useState } from 'react';
import { StatusDot } from '../../../components/StatusDot';
import { CaretDown, CaretRight } from '@phosphor-icons/react';
import { pushToast } from '../../../lib/toast';
import { validationMessage } from '../../../lib/apiClient';
import { openDevicePage } from '../../device-page/lib/location';
import { useApplySuggestions, useSiteKinds, useSiteSuggestions, type ApplyItem, type SiteSuggestion } from '../api/sites';
import { card, field, openSites, primaryBtn, quietBtn, td, th, typeSummary } from '../lib/ui';

const PAGE = 25;

/**
 * Suggested sites: the groupings Site health makes on its own (the devices behind each router,
 * then the address range they share), for devices with no site yet. Name the real places and
 * create them; several rows can be merged into one site. A row that leans towards an existing
 * site offers to add its devices to it. Nothing changes until Create.
 */
export function SiteSuggestionsList() {
    const { data: suggestions, isLoading } = useSiteSuggestions(true);
    const { data: kinds } = useSiteKinds();
    const apply = useApplySuggestions();
    const [q, setQ] = useState('');
    const [foundBy, setFoundBy] = useState<'' | SiteSuggestion['found_by']>('');
    const [minDevices, setMinDevices] = useState(3);
    const [limit, setLimit] = useState(PAGE);
    const [names, setNames] = useState<Record<string, string>>({});
    const [selected, setSelected] = useState<string[]>([]);
    const [open, setOpen] = useState<string | null>(null);
    const [kind, setKind] = useState('other');
    const [merge, setMerge] = useState(false);

    const filtered = useMemo(() => {
        const needle = q.trim().toLowerCase();
        return (suggestions ?? []).filter(
            (s) =>
                s.device_count >= minDevices &&
                (!foundBy || s.found_by === foundBy) &&
                (!needle || [s.name, s.router?.name, s.site?.name, ...s.blocks, ...s.sample].some((v) => v?.toLowerCase().includes(needle))),
        );
    }, [suggestions, q, foundBy, minDevices]);
    const shown = filtered.slice(0, limit);

    const byKey = useMemo(() => new Map((suggestions ?? []).map((s) => [s.key, s])), [suggestions]);
    const picked = selected.map((k) => byKey.get(k)).filter((s): s is SiteSuggestion => s !== undefined);
    const nameOf = (s: SiteSuggestion) => (names[s.key] ?? s.name ?? '').trim();
    const newOnes = picked.filter((s) => s.found_by !== 'site');
    const additions = picked.filter((s) => s.found_by === 'site');
    const deviceTotal = picked.reduce((n, s) => n + s.device_count, 0);
    const canMerge = newOnes.length > 1 && additions.length <= 1;
    const merging = merge && canMerge;
    const unnamed = merging ? (additions.length === 0 && !nameOf(newOnes[0]) ? 1 : 0) : newOnes.filter((s) => !nameOf(s)).length;

    function toggle(key: string) {
        setSelected((sel) => (sel.includes(key) ? sel.filter((k) => k !== key) : [...sel, key]));
    }

    function create() {
        let items: ApplyItem[];
        if (merging) {
            // One site from all of them: an existing site among them takes the rest.
            items = [{ name: additions.length ? null : nameOf(newOnes[0]), kind, keys: picked.map((s) => s.key) }];
        } else {
            items = picked.map((s) => (s.found_by === 'site' ? { keys: [s.key] } : { name: nameOf(s), kind, keys: [s.key] }));
        }
        apply.mutate(items, {
            onSuccess: (r) => {
                setSelected([]);
                setMerge(false);
                pushToast({
                    title: r.created ? `Created ${r.created} ${r.created === 1 ? 'site' : 'sites'}` : 'Devices added',
                    detail: `${r.assigned} ${r.assigned === 1 ? 'device' : 'devices'} placed.`,
                    tone: 'up',
                });
                if (r.sites.length === 1) openSites({ page: 'site', id: r.sites[0] });
            },
            onError: (err) => pushToast({ title: 'Couldn\'t create the sites', detail: validationMessage(err), tone: 'down' }),
        });
    }

    const buttonLabel = merging
        ? additions.length
            ? `Add all to ${additions[0].site?.name}`
            : 'Create 1 site'
        : newOnes.length && additions.length
          ? `Create ${newOnes.length}, add ${additions.length}`
          : newOnes.length
            ? `Create ${newOnes.length} ${newOnes.length === 1 ? 'site' : 'sites'}`
            : `Add to ${additions.length === 1 ? additions[0].site?.name : `${additions.length} sites`}`;

    return (
        <div className="space-y-4">
            <p className="max-w-3xl text-xs leading-relaxed text-white/55">
                These are the groupings Site health makes on its own: the devices behind each router, then the address range they share. Name the real
                places and create them. Nothing changes until you do, and devices taken off a site by hand never come back here.
            </p>

            <div className="flex flex-wrap items-end justify-between gap-3">
                <div className="flex flex-wrap items-end gap-3">
                    <label className="flex w-64 flex-col gap-1 text-xs text-white/55">
                        Search
                        <input type="search" value={q} onChange={(e) => { setQ(e.target.value); setLimit(PAGE); }} placeholder="Name, router, address or device" className={field} />
                    </label>
                    <label className="flex w-52 flex-col gap-1 text-xs text-white/55">
                        Found by
                        <select value={foundBy} onChange={(e) => { setFoundBy(e.target.value as typeof foundBy); setLimit(PAGE); }} className={field}>
                            <option value="">Anything</option>
                            <option value="router">Router</option>
                            <option value="block">Address range only</option>
                            <option value="site">Leans towards a site</option>
                        </select>
                    </label>
                    <label className="flex w-36 flex-col gap-1 text-xs text-white/55">
                        At least
                        <select value={minDevices} onChange={(e) => { setMinDevices(Number(e.target.value)); setLimit(PAGE); }} className={field}>
                            <option value={1}>1 device</option>
                            <option value={3}>3 devices</option>
                            <option value={10}>10 devices</option>
                        </select>
                    </label>
                </div>
            </div>

            {picked.length > 0 && (
                <section className="sticky top-0 z-10 flex flex-wrap items-end gap-3 rounded-2xl bg-surface-2/95 px-4 py-3 ring-1 ring-emerald-400/25 backdrop-blur">
                    <p className="mr-auto self-center text-sm text-white/75">
                        {picked.length} selected · {deviceTotal} {deviceTotal === 1 ? 'device' : 'devices'}
                    </p>
                    {canMerge && (
                        <label className="flex items-center gap-2 self-center text-sm text-white/75">
                            <input type="checkbox" checked={merge} onChange={(e) => setMerge(e.target.checked)} className="accent-emerald-500" />
                            Make them one site
                        </label>
                    )}
                    {merging && !additions.length && (
                        <label className="flex w-56 flex-col gap-1 text-xs text-white/55">
                            Name of the site
                            <input value={nameOf(newOnes[0])} onChange={(e) => setNames((n) => ({ ...n, [newOnes[0].key]: e.target.value }))} className={field} />
                        </label>
                    )}
                    {newOnes.length > 0 && !(merging && additions.length) && (
                        <label className="flex w-44 flex-col gap-1 text-xs text-white/55">
                            Kind for new sites
                            <select value={kind} onChange={(e) => setKind(e.target.value)} className={field}>
                                {kinds?.map((k) => <option key={k.key} value={k.key}>{k.label}</option>)}
                            </select>
                        </label>
                    )}
                    <button type="button" onClick={() => setSelected([])} className={quietBtn}>Clear</button>
                    <button type="button" onClick={create} disabled={apply.isPending || unnamed > 0} title={unnamed ? 'Name every new site first' : undefined} className={primaryBtn}>
                        {apply.isPending ? 'Saving…' : buttonLabel}
                    </button>
                </section>
            )}

            {isLoading ? (
                <p className="text-xs text-white/45">Looking at your routers and address ranges…</p>
            ) : !filtered.length ? (
                <div className={card}>
                    <p className="text-sm text-white/70">{suggestions?.length ? 'No suggestion matches.' : 'Nothing to suggest: every device has a site.'}</p>
                </div>
            ) : (
                <div className="overflow-x-auto rounded-2xl ring-1 ring-white/[0.08]">
                    <table className="w-full min-w-[920px] border-separate border-spacing-0 bg-white/[0.02]">
                        <thead>
                            <tr className="[&>th]:border-b [&>th]:border-white/10">
                                <th scope="col" className={`${th} w-[4%]`}>
                                    <input
                                        type="checkbox"
                                        aria-label="Select all shown"
                                        checked={shown.length > 0 && shown.every((s) => selected.includes(s.key))}
                                        onChange={(e) => setSelected(e.target.checked ? [...new Set([...selected, ...shown.map((s) => s.key)])] : selected.filter((k) => !shown.some((s) => s.key === k)))}
                                        className="accent-emerald-500"
                                    />
                                </th>
                                <th scope="col" className={`${th} w-[26%]`}>Site name</th>
                                <th scope="col" className={`${th} w-[24%]`}>Found by</th>
                                <th scope="col" className={`${th} w-[8%] text-right`}>Devices</th>
                                <th scope="col" className={`${th} w-[38%]`}>What's there</th>
                            </tr>
                        </thead>
                        <tbody>
                            {shown.map((s) => (
                                <Fragment key={s.key}>
                                    <tr className="[&>td]:border-b [&>td]:border-white/[0.05]">
                                        <td className={td}>
                                            <input type="checkbox" checked={selected.includes(s.key)} onChange={() => toggle(s.key)} aria-label={`Select ${s.name || s.blocks[0] || s.key}`} className="mt-2.5 accent-emerald-500" />
                                        </td>
                                        <td className={td}>
                                            {s.found_by === 'site' ? (
                                                <p className="pt-1.5 text-sm">
                                                    Add to <span className="font-semibold text-white">{s.site?.name}</span>
                                                </p>
                                            ) : (
                                                <input
                                                    value={names[s.key] ?? s.name ?? ''}
                                                    onChange={(e) => setNames((n) => ({ ...n, [s.key]: e.target.value }))}
                                                    placeholder="Name this place"
                                                    aria-label="Site name"
                                                    maxLength={255}
                                                    className={`${field} font-semibold`}
                                                />
                                            )}
                                        </td>
                                        <td className={`${td} break-words`}>
                                            {s.found_by === 'router' ? (
                                                <>Router <span className="text-white">{s.router?.name}</span></>
                                            ) : s.found_by === 'block' ? (
                                                'Address range only'
                                            ) : (
                                                'Mostly at this site already'
                                            )}
                                            {!!s.blocks.length && <div className="font-mono text-xs text-white/45">{s.blocks.join(', ')}</div>}
                                        </td>
                                        <td className={`${td} text-right tabular-nums`}>{s.device_count}</td>
                                        <td className={td}>
                                            <div className="flex items-start justify-between gap-3">
                                                <div className="min-w-0">
                                                    {typeSummary(s.types)}
                                                    {s.devices_down > 0 && <span className="text-rose-300"> · {s.devices_down} down</span>}
                                                    {!!s.sample.length && <div className="truncate text-xs text-white/45">{s.sample.join(', ')}{s.device_count > s.sample.length ? ' …' : ''}</div>}
                                                </div>
                                                <button
                                                    type="button"
                                                    onClick={() => setOpen(open === s.key ? null : s.key)}
                                                    aria-expanded={open === s.key}
                                                    className={`${quietBtn} shrink-0`}
                                                >
                                                    {open === s.key ? <CaretDown className="h-3.5 w-3.5" /> : <CaretRight className="h-3.5 w-3.5" />} Devices
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                    {open === s.key && (
                                        <tr>
                                            <td colSpan={5} className="border-b border-white/[0.05] bg-white/[0.015] px-12 py-3">
                                                <ul className="grid gap-x-6 gap-y-1 text-xs sm:grid-cols-2 lg:grid-cols-3">
                                                    {s.devices.map((d) => (
                                                        <li key={d.id} className="flex min-w-0 items-center gap-2">
                                                            {d.paused ? (
                                                                <StatusDot status={d.status} paused className="h-2 w-2" />
                                                            ) : (
                                                                <span className={`h-1.5 w-1.5 shrink-0 rounded-full ${d.status === 'down' ? 'bg-rose-400' : d.status === 'up' ? 'bg-emerald-400' : 'bg-white/30'}`} aria-hidden />
                                                            )}
                                                            <button type="button" onClick={() => openDevicePage(d.id)} className="truncate text-left text-white/80 hover:text-emerald-300">{d.name}</button>
                                                            <span className="shrink-0 font-mono text-white/40">{d.mgmt_ip}</span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            </td>
                                        </tr>
                                    )}
                                </Fragment>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {filtered.length > shown.length && (
                <div className="flex items-center justify-between gap-3 text-xs text-white/55">
                    <span>Showing {shown.length} of {filtered.length}, largest first.</span>
                    <button type="button" onClick={() => setLimit((l) => l + PAGE)} className={quietBtn}>Show {Math.min(PAGE, filtered.length - shown.length)} more</button>
                </div>
            )}
        </div>
    );
}
