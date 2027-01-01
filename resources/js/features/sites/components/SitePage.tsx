import { useEffect, useMemo, useState } from 'react';
import { StatusDot } from '../../../components/StatusDot';
import { ArrowLeft, Buildings, Pulse, Trash, TreeStructure, Warning, Wind, X } from '@phosphor-icons/react';
import { useIsAdmin, useCurrentUser } from '../../auth/api/auth';
import { ConfirmDialog } from '../../../components/Dialog';
import { pushToast } from '../../../lib/toast';
import { validationMessage } from '../../../lib/apiClient';
import { openDevicePage } from '../../device-page/lib/location';
import { navigateTo, setView } from '../../../lib/shellStore';
import { viewedHref, type ViewedPlace } from '../../../lib/place';
import {
    SOURCE_LABEL,
    useAddSiteDevices,
    useDeleteSite,
    useRemoveSiteDevices,
    useSaveSite,
    useSiteCandidates,
    useSiteDevices,
    useSiteKinds,
    useSitesPage,
    type CandidateBy,
    type SiteDevice,
    type SiteInput,
    type SiteRow,
} from '../api/sites';
import { ipKey } from '../lib/ipKey';
import { card, field, openSites, primaryBtn, quietBtn, td, th } from '../lib/ui';
import { DeviceBulkBar } from './DeviceBulkBar';
import { PickBox } from './PickBox';
import { SortTh, type Sort } from './SortTh';

const TYPE_LABEL: Record<string, string> = { router: 'Router', switch: 'Switch', ap: 'AP', server: 'Server', internet: 'Internet', unknown: 'Unknown' };

/** One site: its details, what it's used for, adding devices, and the devices at it. */
export function SitePage({ siteId }: { siteId: number }) {
    const { data: sites, isLoading } = useSitesPage();
    const site = sites?.find((s) => s.id === siteId);
    const isAdmin = useIsAdmin();
    const { data: me } = useCurrentUser();
    const here: ViewedPlace = { kind: 'site', id: siteId, only: false };
    const { data: devices } = useSiteDevices(siteId);
    const del = useDeleteSite();
    const [confirming, setConfirming] = useState(false);

    if (isLoading) return <Shell><p className="text-xs text-white/45">Loading…</p></Shell>;
    if (!site) {
        return (
            <Shell>
                <div className={card}>
                    <p className="text-sm text-white/70">This site doesn't exist any more.</p>
                    <button type="button" onClick={() => openSites()} className={`${quietBtn} mt-3`}>Back to sites</button>
                </div>
            </Shell>
        );
    }

    // A paused device's "down" is a leftover from before it was paused: counted apart, not as down.
    const down = devices?.filter((d) => !d.paused && d.status === 'down').length ?? 0;
    const paused = devices?.filter((d) => d.paused).length ?? 0;

    return (
        <Shell>
            <button type="button" onClick={() => openSites()} className="inline-flex items-center gap-1.5 text-xs text-white/55 hover:text-white">
                <ArrowLeft className="h-3.5 w-3.5" /> Sites
            </button>
            <header className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-3">
                    <span className="grid h-9 w-9 place-items-center rounded-xl bg-emerald-500/15 text-emerald-300 ring-1 ring-emerald-400/20">
                        <Buildings weight="light" className="h-5 w-5" />
                    </span>
                    <h1 className="text-lg font-bold tracking-tight text-white">{site.name}</h1>
                    <span className="text-sm text-white/55">
                        {devices?.length ?? site.device_count ?? 0} devices ·{' '}
                        {down ? <span className="text-rose-300">{down} down</span> : <span className="text-emerald-300">{paused ? 'all live devices up' : 'all up'}</span>}
                        {paused > 0 && <span className="text-white/55"> · {paused} paused</span>}
                    </span>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    {me?.can_view_outages !== false && (
                        <>
                            <button type="button" onClick={() => navigateTo(viewedHref('/availability', here))} className={quietBtn}>
                                <Pulse className="h-3.5 w-3.5" /> Availability
                            </button>
                            <button type="button" onClick={() => navigateTo(viewedHref('/outages', here))} className={quietBtn}>
                                <Warning className="h-3.5 w-3.5" /> Outages
                            </button>
                        </>
                    )}
                    <button type="button" onClick={() => navigateTo(viewedHref('/smokeshow', here))} className={quietBtn}>
                        <Wind className="h-3.5 w-3.5" /> Smokeshow
                    </button>
                    <button type="button" onClick={() => navigateTo(`/topologies/site/${site.id}`)} className={quietBtn}>
                        <TreeStructure className="h-3.5 w-3.5" /> Check topology
                    </button>
                    {isAdmin && (
                        <button type="button" onClick={() => setConfirming(true)} className="inline-flex items-center gap-1.5 rounded-full bg-rose-500/10 px-3 py-1.5 text-xs font-medium text-rose-300 ring-1 ring-rose-400/30 transition hover:bg-rose-500/20">
                            <Trash className="h-3.5 w-3.5" /> Delete site
                        </button>
                    )}
                </div>
            </header>

            <div className="flex flex-wrap items-start gap-5">
                <div className="flex w-full flex-col gap-5 lg:w-[340px] lg:shrink-0">
                    <Details key={site.id} site={site} editable={isAdmin} deviceCount={devices?.length ?? 0} />
                    <UsedBy site={site} />
                </div>
                <div className="flex min-w-0 flex-1 basis-[520px] flex-col gap-4">
                    {isAdmin && <AddDevices siteId={site.id} />}
                    <DeviceTable key={site.id} siteId={site.id} siteName={site.name} editable={isAdmin} />
                </div>
            </div>

            {confirming && (
                <ConfirmDialog
                    title={`Delete ${site.name}?`}
                    message="Its devices stay monitored; they just won't be at a site any more. Suggestions may offer them again."
                    confirmLabel="Delete site"
                    tone="danger"
                    busy={del.isPending}
                    onClose={() => setConfirming(false)}
                    onConfirm={() =>
                        del.mutate(site.id, {
                            onSuccess: () => {
                                setConfirming(false);
                                openSites();
                            },
                            onError: () => pushToast({ title: 'Couldn\'t delete the site', tone: 'down' }),
                        })
                    }
                />
            )}
        </Shell>
    );
}

function Shell({ children }: { children: React.ReactNode }) {
    return (
        <div className="h-full overflow-y-auto p-6 lg:p-8">
            <div className="animate-rise space-y-5">{children}</div>
        </div>
    );
}

function toInput(s: SiteRow): Record<keyof SiteInput, string> {
    return {
        name: s.name,
        kind: s.kind,
        address: s.address ?? '',
        latitude: s.latitude === null ? '' : String(s.latitude),
        longitude: s.longitude === null ? '' : String(s.longitude),
        external_ref: s.external_ref ?? '',
        note: s.note ?? '',
    };
}

function Details({ site, editable, deviceCount }: { site: SiteRow; editable: boolean; deviceCount: number }) {
    const { data: kinds } = useSiteKinds();
    const save = useSaveSite();
    const [form, setForm] = useState(() => toInput(site));
    useEffect(() => setForm(toInput(site)), [site]);
    const set = (k: keyof SiteInput) => (e: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) => setForm((f) => ({ ...f, [k]: e.target.value }));
    const dirty = JSON.stringify(form) !== JSON.stringify(toInput(site));
    const halfPoint = (form.latitude.trim() === '') !== (form.longitude.trim() === '');
    const noPoint = form.latitude.trim() === '' && form.longitude.trim() === '';

    function submit(e: React.FormEvent) {
        e.preventDefault();
        const num = (v: string) => (v.trim() === '' ? null : Number(v));
        const blank = (v: string) => (v.trim() === '' ? null : v.trim());
        save.mutate(
            {
                id: site.id,
                name: form.name.trim(),
                kind: form.kind,
                address: blank(form.address),
                latitude: num(form.latitude),
                longitude: num(form.longitude),
                external_ref: blank(form.external_ref),
                note: blank(form.note),
            },
            {
                onSuccess: () => pushToast({ title: 'Site saved', tone: 'info' }),
                onError: (err) => pushToast({ title: 'Couldn\'t save the site', detail: validationMessage(err), tone: 'down' }),
            },
        );
    }

    const label = 'flex flex-col gap-1 text-xs text-white/55';
    return (
        <form onSubmit={submit} className={`${card} flex flex-col gap-3`}>
            <h2 className="text-sm font-bold text-white">Details</h2>
            <fieldset disabled={!editable} className="flex flex-col gap-3">
                <label className={label}>Name<input value={form.name} onChange={set('name')} required maxLength={255} className={field} /></label>
                <label className={label}>
                    Kind
                    <select value={form.kind} onChange={set('kind')} className={field}>
                        {kinds?.map((k) => <option key={k.key} value={k.key}>{k.label}</option>)}
                        {kinds && !kinds.some((k) => k.key === form.kind) && <option value={form.kind}>{form.kind}</option>}
                    </select>
                </label>
                <label className={label}>Address<input value={form.address} onChange={set('address')} maxLength={255} className={field} /></label>
                <div className="flex gap-2">
                    <label className={`${label} flex-1`}>Latitude<input value={form.latitude} onChange={set('latitude')} inputMode="decimal" placeholder="eg 40.0000" className={field} /></label>
                    <label className={`${label} flex-1`}>Longitude<input value={form.longitude} onChange={set('longitude')} inputMode="decimal" placeholder="eg -100.0000" className={field} /></label>
                </div>
                {halfPoint ? (
                    <p className="text-xs text-rose-300">Fill in both, or neither.</p>
                ) : noPoint && deviceCount > 0 ? (
                    <p className="text-xs text-amber-300/90">No point yet, so the geo map can't place these {deviceCount} devices from the site.</p>
                ) : null}
                <label className={label}>Reference<input value={form.external_ref} onChange={set('external_ref')} maxLength={255} placeholder="Job number or ID in another system" className={field} /></label>
                <label className={label}>Note<textarea value={form.note} onChange={set('note')} rows={3} maxLength={5000} className={`${field} resize-y`} /></label>
            </fieldset>
            {editable && (
                <div className="flex justify-end">
                    <button type="submit" disabled={!dirty || halfPoint || !form.name.trim() || save.isPending} className={primaryBtn}>
                        {save.isPending ? 'Saving…' : 'Save'}
                    </button>
                </div>
            )}
        </form>
    );
}

function UsedBy({ site }: { site: SiteRow }) {
    const placed = site.latitude !== null && site.longitude !== null;
    const row = 'flex flex-col gap-0.5';
    const ranges = site.ranges ?? [];
    return (
        <section className={`${card} flex flex-col gap-3`}>
            <h2 className="text-sm font-bold text-white">Used by</h2>
            <div className={row}>
                <p className="text-sm text-white/85">Geo map</p>
                <p className="text-xs text-white/55">{placed ? 'Places devices without their own pin at the site\'s point.' : 'Needs a point (latitude and longitude) to place the devices.'}</p>
            </div>
            <div className={row}>
                <p className="text-sm text-white/85">Discovery</p>
                <p className="text-xs text-white/55">
                    {ranges.length
                        ? `Devices added from ${ranges.length === 1 ? 'this scan range' : 'these scan ranges'} are put here:`
                        : 'No scan range puts the devices it finds here. Choose this site on a range in Discovery.'}
                </p>
                {ranges.map((r) => (
                    <p key={r.id} className="text-xs">
                        <span className="font-mono text-emerald-300/80">{r.cidr}</span>
                        {r.label ? <span className="text-white/45"> {r.label}</span> : null}
                    </p>
                ))}
                <button type="button" onClick={() => setView('discovery')} className="self-start text-xs text-sky-300/80 hover:text-sky-200">
                    Open Discovery
                </button>
            </div>
        </section>
    );
}

function AddDevices({ siteId }: { siteId: number }) {
    const [by, setBy] = useState<CandidateBy>('q');
    const [text, setText] = useState('');
    const [behind, setBehind] = useState<{ id: number; name: string } | null>(null);
    const [picked, setPicked] = useState<number[]>([]);
    const [debounced, setDebounced] = useState('');
    useEffect(() => {
        const t = setTimeout(() => setDebounced(text), 250);
        return () => clearTimeout(t);
    }, [text]);
    const value = by === 'behind' ? String(behind?.id ?? '') : debounced;
    const { data, isFetching, isError } = useSiteCandidates(siteId, by, value);
    const add = useAddSiteDevices(siteId);
    const results = data?.data ?? [];
    const addable = results.filter((d) => !d.here);
    const moving = results.filter((d) => picked.includes(d.id) && d.site && !d.here).length;

    function mode(next: CandidateBy) {
        setBy(next);
        setPicked([]);
        if (next !== 'behind') setBehind(null);
        setText('');
        setDebounced('');
    }

    function submit() {
        add.mutate(picked, {
            onSuccess: (n) => {
                setPicked([]);
                pushToast({ title: `Added ${n} ${n === 1 ? 'device' : 'devices'}`, tone: 'up' });
            },
            onError: (err) => pushToast({ title: 'Couldn\'t add the devices', detail: validationMessage(err), tone: 'down' }),
        });
    }

    const seg = (active: boolean) => `rounded-lg px-3 py-1.5 text-xs transition ${active ? 'bg-emerald-500/20 font-semibold text-emerald-200' : 'text-white/65 hover:text-white'}`;
    return (
        <section className="flex flex-col gap-3 rounded-2xl bg-emerald-500/[0.05] p-5 ring-1 ring-emerald-400/20">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="text-sm font-bold text-white">Add devices</h2>
                <div role="group" aria-label="Find devices by" className="flex rounded-xl bg-white/[0.04] p-0.5 ring-1 ring-white/10">
                    <button type="button" aria-pressed={by === 'q'} onClick={() => mode('q')} className={seg(by === 'q')}>Search</button>
                    <button type="button" aria-pressed={by === 'behind'} onClick={() => mode('behind')} className={seg(by === 'behind')}>Everything behind a device</button>
                    <button type="button" aria-pressed={by === 'cidr'} onClick={() => mode('cidr')} className={seg(by === 'cidr')}>Address range</button>
                </div>
            </div>

            {by === 'behind' && behind ? (
                <div className="flex items-center justify-between gap-3 rounded-xl bg-white/[0.03] px-3 py-2 text-sm ring-1 ring-white/10">
                    <span>Everything behind <span className="font-semibold text-white">{behind.name}</span>, and it</span>
                    <button type="button" onClick={() => { setBehind(null); setPicked([]); }} className={quietBtn}>Pick another</button>
                </div>
            ) : (
                <input
                    type="search"
                    value={text}
                    onChange={(e) => setText(e.target.value)}
                    placeholder={by === 'cidr' ? 'eg 10.20.0.0/16' : by === 'behind' ? 'Find the device, then choose "behind it"' : 'Name, alias or address'}
                    aria-label={by === 'cidr' ? 'Address range' : 'Search devices'}
                    className={field}
                />
            )}
            {by === 'behind' && !behind && <BehindPicker siteId={siteId} text={debounced} onPick={(d) => { setBehind(d); setPicked([]); }} />}

            {by !== 'behind' || behind ? (
                <>
                    {isError && by === 'cidr' && <p className="text-xs text-rose-300">Use a range like 10.20.0.0/16.</p>}
                    {results.length > 0 && (
                        <>
                            <div className="flex items-center justify-between text-xs text-white/55">
                                <span>
                                    {data?.meta.total} found{data && data.meta.total > results.length ? `, showing ${results.length}` : ''}
                                    {isFetching ? '…' : ''}
                                </span>
                                <button
                                    type="button"
                                    onClick={() => setPicked(picked.length === addable.length ? [] : addable.map((d) => d.id))}
                                    className="text-emerald-300 hover:text-emerald-200"
                                >
                                    {picked.length === addable.length && addable.length ? 'Select none' : 'Select all'}
                                </button>
                            </div>
                            <ul className="flex max-h-72 flex-col gap-1 overflow-y-auto">
                                {results.map((d) => (
                                    <li key={d.id}>
                                        <label className={`flex items-center gap-3 rounded-lg px-3 py-1.5 text-sm ${d.here ? 'opacity-60' : 'bg-white/[0.03] hover:bg-white/[0.05]'}`}>
                                            <input
                                                type="checkbox"
                                                disabled={d.here}
                                                checked={d.here || picked.includes(d.id)}
                                                onChange={() => setPicked((p) => (p.includes(d.id) ? p.filter((x) => x !== d.id) : [...p, d.id]))}
                                                className="accent-emerald-500"
                                            />
                                            <span className="min-w-0 flex-1 truncate">
                                                {d.alias || d.name} <span className="font-mono text-xs text-white/45">{d.mgmt_ip}</span>
                                            </span>
                                            <span className={`shrink-0 text-xs ${d.here ? 'text-white/50' : d.site ? 'text-amber-300/90' : 'text-white/50'}`}>
                                                {d.here ? 'Already here' : d.site ? `At ${d.site.name}, will move` : d.grouping ? `Suggested with ${d.grouping}` : 'No site'}
                                            </span>
                                        </label>
                                    </li>
                                ))}
                            </ul>
                        </>
                    )}
                    {value.trim() !== '' && !isFetching && !isError && data && results.length === 0 && <p className="text-xs text-white/45">Nothing found.</p>}
                    {picked.length > 0 && (
                        <div className="flex items-center justify-end gap-3">
                            {moving > 0 && <span className="text-xs text-amber-300/90">{moving} will move from another site.</span>}
                            <button type="button" onClick={submit} disabled={add.isPending} className={primaryBtn}>
                                {add.isPending ? 'Adding…' : `Add ${picked.length} ${picked.length === 1 ? 'device' : 'devices'}`}
                            </button>
                        </div>
                    )}
                </>
            ) : null}
        </section>
    );
}

/** Find the device to take everything behind, by search. */
function BehindPicker({ siteId, text, onPick }: { siteId: number; text: string; onPick: (d: { id: number; name: string }) => void }) {
    const { data } = useSiteCandidates(siteId, 'q', text);
    const rows = useMemo(() => (data?.data ?? []).slice(0, 12), [data]);
    if (!rows.length) return null;
    return (
        <ul className="flex flex-col gap-1">
            {rows.map((d) => (
                <li key={d.id} className="flex items-center gap-3 rounded-lg bg-white/[0.03] px-3 py-1.5 text-sm">
                    <span className="min-w-0 flex-1 truncate">
                        {d.alias || d.name} <span className="font-mono text-xs text-white/45">{d.mgmt_ip}</span> <span className="text-xs text-white/45">{TYPE_LABEL[d.device_type]}</span>
                    </span>
                    <button type="button" onClick={() => onPick({ id: d.id, name: d.alias || d.name })} className={quietBtn}>Behind it</button>
                </li>
            ))}
        </ul>
    );
}

type SortCol = 'device' | 'address' | 'type' | 'status' | 'source';

const deviceName = (d: SiteDevice) => d.alias || d.name;
const typeLabel = (d: SiteDevice) => TYPE_LABEL[d.device_type] ?? d.device_type;
const sourceLabel = (d: SiteDevice) => (d.site_source ? SOURCE_LABEL[d.site_source] : '');
const byName = (a: SiteDevice, b: SiteDevice) => deviceName(a).localeCompare(deviceName(b), undefined, { numeric: true });

const COMPARE: Record<SortCol, (a: SiteDevice, b: SiteDevice) => number> = {
    device: byName,
    address: (a, b) => ipKey(a.mgmt_ip) - ipKey(b.mgmt_ip),
    type: (a, b) => typeLabel(a).localeCompare(typeLabel(b)),
    // Down first, then paused, unknown and up.
    status: (a, b) => (a.paused ? 'paused' : a.status).localeCompare(b.paused ? 'paused' : b.status),
    source: (a, b) => sourceLabel(a).localeCompare(sourceLabel(b)),
};

/** The devices at the site. Admins can tick several to move to another site or take off this one. */
function DeviceTable({ siteId, siteName, editable }: { siteId: number; siteName: string; editable: boolean }) {
    const { data: devices, isLoading } = useSiteDevices(siteId);
    const remove = useRemoveSiteDevices(siteId);

    const [sort, setSort] = useState<Sort<SortCol>>({ col: 'device', dir: 'asc' });
    const [q, setQ] = useState('');
    const [picked, setPicked] = useState<Set<number>>(() => new Set());
    const [confirming, setConfirming] = useState(false);

    const rows = useMemo(() => {
        const dir = sort.dir === 'asc' ? 1 : -1;
        return [...(devices ?? [])].sort((a, b) => dir * COMPARE[sort.col](a, b) || byName(a, b));
    }, [devices, sort]);
    // Only what's still here: a ticked device may have been moved or removed since.
    const pickedIds = useMemo(() => rows.filter((d) => picked.has(d.id)).map((d) => d.id), [rows, picked]);
    const shown = useMemo(() => {
        const needle = q.trim().toLowerCase();
        return needle ? rows.filter((d) => [d.name, d.alias, d.mgmt_ip].some((v) => v?.toLowerCase().includes(needle))) : rows;
    }, [rows, q]);
    const shownPicked = shown.filter((d) => picked.has(d.id)).length;
    const hiddenPicked = pickedIds.length - shownPicked;
    const allPicked = shown.length > 0 && shownPicked === shown.length;
    const count = `${pickedIds.length} ${pickedIds.length === 1 ? 'device' : 'devices'}`;

    function toggle(id: number) {
        setPicked((prev) => {
            const next = new Set(prev);
            if (!next.delete(id)) next.add(id);
            return next;
        });
    }

    /** Tick or untick every device the search shows, leaving the rest as they are. */
    function toggleShown() {
        setPicked((prev) => {
            const next = new Set(prev);
            for (const d of shown) {
                if (allPicked) next.delete(d.id);
                else next.add(d.id);
            }
            return next;
        });
    }

    function onSort(col: SortCol) {
        setSort((s) => (s.col === col ? { col, dir: s.dir === 'asc' ? 'desc' : 'asc' } : { col, dir: 'asc' }));
    }

    function dropPicked() {
        remove.mutate(pickedIds, {
            onSuccess: (removed) => {
                pushToast({ title: `Took ${removed} ${removed === 1 ? 'device' : 'devices'} off ${siteName}`, detail: 'They won\'t be suggested for a site again.', tone: 'info' });
                setPicked(new Set());
                setConfirming(false);
            },
            onError: (err) => pushToast({ title: 'Couldn\'t remove the devices', detail: validationMessage(err), tone: 'down' }),
        });
    }

    function drop(id: number, name: string) {
        remove.mutate([id], {
            onSuccess: () => pushToast({ title: `Took ${name} off this site`, detail: 'It won\'t be suggested for a site again.', tone: 'info' }),
            onError: () => pushToast({ title: 'Couldn\'t remove the device', tone: 'down' }),
        });
    }

    if (isLoading) return <p className="text-xs text-white/45">Loading devices…</p>;
    if (!devices?.length) return <div className={card}><p className="text-sm text-white/60">No devices at this site yet.</p></div>;

    const sortProps = { sort, onSort };

    return (
        <div className="space-y-2">
            <div className="flex flex-wrap items-center gap-3">
                <input
                    type="search"
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                    placeholder="Search by name or address"
                    aria-label="Search the devices at this site"
                    className={`${field} max-w-xs`}
                />
                {q.trim() && (
                    <span className="text-xs text-white/55">
                        {shown.length} of {rows.length}
                    </span>
                )}
            </div>
            {editable && pickedIds.length > 0 && (
                <DeviceBulkBar deviceIds={pickedIds} hidden={hiddenPicked} fromSiteId={siteId} onDone={() => setPicked(new Set())}>
                    <button
                        type="button"
                        onClick={() => setConfirming(true)}
                        disabled={remove.isPending}
                        className="rounded-full bg-rose-500/10 px-3 py-1.5 text-xs font-medium text-rose-300 ring-1 ring-rose-400/30 transition hover:bg-rose-500/20 disabled:opacity-40"
                    >
                        Remove from site
                    </button>
                </DeviceBulkBar>
            )}
            <div className="overflow-x-auto rounded-2xl ring-1 ring-white/[0.08]">
                <table className="w-full min-w-[640px] border-separate border-spacing-0 bg-white/[0.02]">
                    <thead>
                        <tr className="[&>th]:border-b [&>th]:border-white/10">
                            {editable && (
                                <th scope="col" className={`${th} w-10`}>
                                    <PickBox
                                        checked={allPicked}
                                        mixed={shownPicked > 0 && !allPicked}
                                        onChange={toggleShown}
                                        label={allPicked ? 'Untick every device shown' : 'Tick every device shown'}
                                    />
                                </th>
                            )}
                            <SortTh col="device" width="w-[38%]" {...sortProps}>Device</SortTh>
                            <SortTh col="address" width="w-[17%]" {...sortProps}>Address</SortTh>
                            <SortTh col="type" width="w-[11%]" {...sortProps}>Type</SortTh>
                            <SortTh col="status" width="w-[9%]" {...sortProps}>Status</SortTh>
                            <SortTh col="source" width="w-[17%]" {...sortProps}>How it got here</SortTh>
                            <th scope="col" className={`${th} w-[6%]`}><span className="sr-only">Remove</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {shown.map((d) => (
                            <tr
                                key={d.id}
                                className={`[&>td]:border-b [&>td]:border-white/[0.05] last:[&>td]:border-b-0 hover:bg-white/[0.02] ${editable && picked.has(d.id) ? 'bg-emerald-500/[0.05]' : ''}`}
                            >
                                {editable && (
                                    <td className={td}>
                                        <PickBox checked={picked.has(d.id)} onChange={() => toggle(d.id)} label={`Tick ${deviceName(d)}`} />
                                    </td>
                                )}
                                <td className={td}>
                                    <button type="button" onClick={() => openDevicePage(d.id)} className="text-left text-white hover:text-emerald-300">{deviceName(d)}</button>
                                </td>
                                <td className={`${td} font-mono text-xs`}>{d.mgmt_ip}</td>
                                <td className={td}>{typeLabel(d)}</td>
                                {d.paused ? (
                                    <td className={`${td} text-slate-200`}>
                                        <span className="inline-flex items-center gap-1.5">
                                            <StatusDot status={d.status} paused pausedAt={d.paused_at} /> Paused
                                        </span>
                                    </td>
                                ) : (
                                    <td className={`${td} ${d.status === 'down' ? 'text-rose-300' : d.status === 'up' ? 'text-emerald-300' : 'text-white/50'}`}>
                                        {d.status === 'up' ? 'Up' : d.status === 'down' ? 'Down' : 'Unknown'}
                                    </td>
                                )}
                                <td className={`${td} ${d.site_source === 'manual' ? 'text-white/85' : 'text-white/55'}`}>{sourceLabel(d)}</td>
                                <td className={td}>
                                    {editable && (
                                        <button
                                            type="button"
                                            onClick={() => drop(d.id, deviceName(d))}
                                            disabled={remove.isPending}
                                            aria-label={`Take ${deviceName(d)} off this site`}
                                            title="Take off this site"
                                            className="grid h-8 w-8 place-items-center rounded-lg text-white/45 transition hover:bg-white/5 hover:text-rose-300"
                                        >
                                            <X className="h-4 w-4" />
                                        </button>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                {!shown.length && <p className="p-4 text-xs text-white/45">No device matches.</p>}
            </div>
            {editable && (
                <p className="text-xs text-white/45">
                    Devices added or taken off here are marked "by hand", so a CSV import, the nearest-site pass or a suggestion never moves them.
                </p>
            )}
            {confirming && (
                <ConfirmDialog
                    title={`Take ${count} off ${siteName}?`}
                    message={
                        <>
                            {hiddenPicked > 0 && `${hiddenPicked} of them ${hiddenPicked === 1 ? "isn't" : "aren't"} shown by the search. `}
                            They stay monitored; they just won't be at a site any more. They count as taken off by hand, so a CSV import, the
                            nearest-site pass or a suggestion won't put them at one again.
                        </>
                    }
                    confirmLabel="Remove from site"
                    tone="danger"
                    busy={remove.isPending}
                    onClose={() => setConfirming(false)}
                    onConfirm={dropPicked}
                />
            )}
        </div>
    );
}
