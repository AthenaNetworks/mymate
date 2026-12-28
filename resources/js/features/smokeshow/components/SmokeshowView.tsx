import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react';
import { ArrowUUpLeft, CaretLeft, CaretRight, LinkSimple, PencilSimple, Plus, Trash, Wind } from '@phosphor-icons/react';
import { ConfirmDialog } from '../../../components/Dialog';
import { copyText } from '../../../lib/copyText';
import { describeScope } from '../../../lib/scope';
import { pushToast } from '../../../lib/toast';
import { useMaps } from '../../maps/api/maps';
import { fmtStamp } from '../../device-page/lib/format';
import { setQuery, useLocationHref } from '../../device-page/lib/location';
import { useGraphRange } from '../../device-page/lib/range';
import { sortDevices, useSmokeDevices, useSmokeRanks } from '../api/smokeshow';
import { LOSS_BANDS } from '../lib/smoke';
import {
    PAGE_SIZES,
    RANGES,
    SORTS,
    STORAGE_KEY,
    newId,
    readState,
    showFromUrl,
    showQuery,
    writeState,
    type SmokeLayout,
    type SmokePrefs,
    type SmokeSort,
    type SmokeState,
    type Smokeshow,
} from '../lib/smokeshowStore';
import { SmokeCard } from './SmokeCard';
import { SmokeshowEditor } from './SmokeshowEditor';

const iconBtn = 'grid h-11 w-11 place-items-center rounded-lg text-white/50 hover:bg-white/5 hover:text-white/85 md:h-8 md:w-8';
const pager = 'rounded-full px-3.5 py-1.5 text-xs text-white/75 ring-1 ring-white/10 hover:bg-white/5 disabled:opacity-35 max-sm:min-h-11';
const group = 'flex items-center gap-0.5 rounded-full bg-white/5 p-0.5 ring-1 ring-white/10';
const MIN_ZOOM_S = 1800; // below this there are too few readings for smoke

function Segments<T extends string | number>({ label, options, value, onChange }: { label: string; options: { value: T; label: string }[]; value: T | null; onChange: (v: T) => void }) {
    return (
        <div className={group} role="group" aria-label={label}>
            {options.map((o) => (
                <button
                    key={o.value}
                    type="button"
                    aria-pressed={o.value === value}
                    onClick={() => onChange(o.value)}
                    className={`min-w-9 flex-1 whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-medium transition-colors max-sm:min-h-10 ${o.value === value ? 'bg-white/10 text-white/90 ring-1 ring-white/15' : 'text-white/50 hover:text-white/80'}`}
                >
                    {o.label}
                </button>
            ))}
        </div>
    );
}

/**
 * Smokeshow (/smokeshow): Smokeping-style latency graphs for the devices a filter picks. Each
 * smokeshow is a name and one filter, saved in this browser; the URL carries both with the range,
 * so a copied link opens the same graphs for someone who hasn't saved it.
 */
export function SmokeshowView() {
    const href = useLocationHref();
    const params = useMemo(() => new URL(href, window.location.origin).searchParams, [href]);
    const [state, setState] = useState<SmokeState>(readState);
    const { shows, prefs } = state;
    const [editing, setEditing] = useState<Smokeshow | 'new' | null>(null);
    const [deleting, setDeleting] = useState<Smokeshow | null>(null);

    // Another tab saved one: pick it up, so this tab doesn't write over it later.
    useEffect(() => {
        const onStorage = (e: StorageEvent) => {
            if (e.key === STORAGE_KEY || e.key === null) setState(readState());
        };
        window.addEventListener('storage', onStorage);
        return () => window.removeEventListener('storage', onStorage);
    }, []);

    function save(next: SmokeState) {
        setState(next);
        return writeState(next);
    }
    const setPrefs = (patch: Partial<SmokePrefs>) => save({ ...state, prefs: { ...prefs, ...patch } });
    function saveShows(next: Smokeshow[]) {
        if (!save({ ...state, shows: next })) pushToast({ title: "This browser isn't keeping smokeshows", detail: 'Its storage is full or turned off, so they last until you close the page.', tone: 'down' });
    }

    const found = useMemo(() => showFromUrl(params, shows), [params, shows]);
    const show = found?.show ?? null;
    const select = (s: Smokeshow) => setQuery(showQuery(s));

    // Keep the URL complete, so copying it from the address bar works as well as Copy link does.
    const missing = useMemo(() => {
        const patch: Record<string, string> = {};
        if (found?.saved) {
            for (const [k, v] of Object.entries(showQuery(found.show))) if (params.get(k) !== v) patch[k] = v;
        }
        if (found && !params.has('range') && !params.has('from')) patch.range = prefs.range;
        return Object.keys(patch).length > 0 ? patch : null;
    }, [found, params, prefs.range]);
    useEffect(() => {
        if (missing) setQuery(missing);
    }, [missing]);

    function finishEdit(name: string, scope: Smokeshow['scope']) {
        const target = editing === 'new' || editing === null ? null : editing;
        const next: Smokeshow = { id: target?.id ?? newId(), name, scope };
        saveShows(target ? shows.map((s) => (s.id === next.id ? next : s)) : [...shows, next]);
        setEditing(null);
        select(next);
    }
    function keepLinked(s: Smokeshow) {
        const next = { ...s, id: newId() };
        saveShows([...shows, next]);
        select(next);
    }
    function remove(s: Smokeshow) {
        saveShows(shows.filter((o) => o.id !== s.id));
        setDeleting(null);
        setQuery({ show: null, name: null, scope: null });
    }

    if (editing) {
        return (
            <div className="h-full overflow-y-auto p-4 sm:p-6 lg:p-8">
                <div className="animate-rise">
                    <h1 className="mb-4 px-1 text-lg font-bold tracking-tight text-white">{editing === 'new' ? 'New smokeshow' : 'Edit smokeshow'}</h1>
                    <SmokeshowEditor initial={editing === 'new' ? null : editing} onSave={finishEdit} onCancel={() => setEditing(null)} />
                </div>
            </div>
        );
    }

    const entries = found && !found.saved ? [found.show, ...shows] : shows;

    return (
        <div className="flex h-full flex-col overflow-hidden p-4 sm:p-6 lg:p-8">
            <header className="mb-4 flex items-center justify-between gap-3 sm:mb-6">
                <div className="flex min-w-0 items-center gap-3">
                    <span className="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-emerald-500/15 text-emerald-300 ring-1 ring-emerald-400/20">
                        <Wind weight="light" className="h-5 w-5" />
                    </span>
                    <div className="min-w-0">
                        <h1 className="text-lg font-bold tracking-tight text-white">Smokeshow</h1>
                        <p className="truncate text-xs text-white/40">Latency and packet loss for the devices you choose</p>
                    </div>
                </div>
                {show && (
                    <button
                        onClick={() => setEditing('new')}
                        aria-label="New smokeshow"
                        title="New smokeshow"
                        className="flex h-11 w-11 shrink-0 items-center justify-center gap-1.5 rounded-full bg-emerald-500 text-sm font-semibold text-emerald-950 hover:bg-emerald-400 sm:h-auto sm:w-auto sm:px-3.5 sm:py-1.5"
                    >
                        <Plus weight="bold" className="h-4 w-4" /> <span className="hidden sm:inline">New smokeshow</span>
                    </button>
                )}
            </header>

            {!show || !found ? (
                <div className="grid flex-1 place-items-center text-center">
                    <div className="flex max-w-sm flex-col items-center gap-3">
                        <Wind weight="light" className="h-11 w-11 text-emerald-300/80" />
                        <h2 className="text-base font-semibold text-white/90">No smokeshows yet</h2>
                        <p className="text-sm text-white/55">Choose some devices to see their latency and packet loss as smoke graphs. Smokeshows are saved in this browser only.</p>
                        <button onClick={() => setEditing('new')} className="mt-1 rounded-full bg-emerald-500 px-5 py-2 text-sm font-semibold text-emerald-950 hover:bg-emerald-400">
                            New smokeshow
                        </button>
                    </div>
                </div>
            ) : (
                <>
                    {entries.length > 1 && (
                        <select
                            aria-label="Smokeshow"
                            value={show.id}
                            onChange={(e) => {
                                const s = entries.find((o) => o.id === e.target.value);
                                if (s) select(s);
                            }}
                            className="mb-3 h-11 w-full shrink-0 rounded-xl bg-white/5 px-3 text-base font-semibold text-white ring-1 ring-white/10 md:hidden"
                        >
                            {entries.map((s) => (
                                <option key={s.id} value={s.id} className="bg-surface">
                                    {s.name}
                                </option>
                            ))}
                        </select>
                    )}
                    <div className="flex min-h-0 flex-1 gap-6">
                        <aside aria-label="Smokeshows" className="hidden w-56 shrink-0 space-y-1 overflow-y-auto p-px md:block">
                            {entries.map((s) => (
                                <button
                                    key={s.id}
                                    onClick={() => select(s)}
                                    aria-current={s.id === show.id ? 'true' : undefined}
                                    className={`flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm transition-colors ${s.id === show.id ? 'bg-white/[0.06] text-white ring-1 ring-white/10' : 'text-white/60 hover:bg-white/[0.03] hover:text-white/85'}`}
                                >
                                    <Wind weight="light" className="h-4 w-4 shrink-0 text-emerald-300/70" />
                                    <span className="min-w-0 flex-1 truncate">{s.name}</span>
                                    {s === found.show && !found.saved && <span className="shrink-0 text-[10px] text-emerald-300/80">not saved</span>}
                                </button>
                            ))}
                        </aside>
                        <main className="min-w-0 flex-1 overflow-y-auto">
                            <Show
                                key={`${show.id}:${JSON.stringify(show.scope)}`}
                                show={show}
                                saved={found.saved}
                                params={params}
                                prefs={prefs}
                                setPrefs={setPrefs}
                                onEdit={() => setEditing(show)}
                                onDelete={() => setDeleting(show)}
                                onKeep={() => keepLinked(show)}
                            />
                        </main>
                    </div>
                </>
            )}

            {deleting && (
                <ConfirmDialog
                    title="Delete smokeshow"
                    icon={<Trash weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Delete smokeshow <span className="font-semibold text-white/85">"{deleting.name}"</span>? The devices and their history stay.
                        </>
                    }
                    confirmLabel="Delete smokeshow"
                    tone="danger"
                    onConfirm={() => remove(deleting)}
                    onClose={() => setDeleting(null)}
                />
            )}
        </div>
    );
}

/** One smokeshow: its controls and a page of graphs. Mounted afresh for each, so it starts on page 1. */
function Show({
    show,
    saved,
    params,
    prefs,
    setPrefs,
    onEdit,
    onDelete,
    onKeep,
}: {
    show: Smokeshow;
    saved: boolean;
    params: URLSearchParams;
    prefs: SmokePrefs;
    setPrefs: (patch: Partial<SmokePrefs>) => void;
    onEdit: () => void;
    onDelete: () => void;
    onKeep: () => void;
}) {
    const { data: maps } = useMaps();
    const control = useGraphRange(params);
    const { range } = control;
    const span = range.to - range.from;
    const [page, setPage] = useState(0);

    const { data: devices, isError } = useSmokeDevices(show.scope);
    const ids = useMemo(() => (devices ?? []).map((d) => d.id).sort((a, b) => a - b), [devices]);
    const ranked = prefs.sort !== 'name';
    const { ranks, failed, done } = useSmokeRanks(ids, range, ranked);
    const sorted = useMemo(() => sortDevices(devices ?? [], ranks, prefs.sort), [devices, ranks, prefs.sort]);
    const silent = ranked && ranks ? ids.filter((id) => ranks.get(id)?.rtt === null).length : 0;

    const pages = Math.max(1, Math.ceil(sorted.length / prefs.perPage));
    const at = Math.min(page, pages - 1);
    const shown = sorted.slice(at * prefs.perPage, (at + 1) * prefs.perPage);

    // Same scale: each graph reports the axis that suits it, and they all use the tallest.
    const [tops, setTops] = useState<Record<number, number | null>>({});
    const onTop = useCallback((id: number, top: number | null) => setTops((t) => (t[id] === top ? t : { ...t, [id]: top })), []);
    const shared = prefs.sameScale ? shown.reduce<number | null>((m, d) => (tops[d.id] == null ? m : Math.max(m ?? 0, tops[d.id] as number)), null) : null;

    const { setWindow } = control;
    const zoom = useCallback(
        (fromMs: number, toMs: number) => {
            let from = fromMs / 1000;
            let to = toMs / 1000;
            if (to - from < MIN_ZOOM_S) {
                to = Math.min((from + to + MIN_ZOOM_S) / 2, Date.now() / 1000);
                from = to - MIN_ZOOM_S;
            }
            setWindow(from, to);
        },
        [setWindow],
    );
    function pickRange(key: string) {
        setPrefs({ range: key });
        control.setPreset(key);
        setPage(0);
    }
    function step(dir: -1 | 1) {
        if (range.to + dir * span >= Date.now() / 1000) control.setPreset(prefs.range);
        else setWindow(range.from + dir * span, range.to + dir * span);
    }
    async function copyLink() {
        const ok = await copyText(window.location.href);
        pushToast(ok ? { title: 'Link copied', tone: 'info' } : { title: "Couldn't copy the link", detail: 'Copy it from the address bar instead.', tone: 'down' });
    }

    let body: ReactNode;
    if (isError && !devices) body = <Note>Couldn't load the devices.</Note>;
    else if (!devices) body = <Note>Loading...</Note>;
    else if (devices.length === 0) body = <Note>No devices match this smokeshow's filter.</Note>;
    else if (ranked && !ranks && !failed)
        body = (
            <Note>
                Working out the order: {done} of {ids.length} devices
            </Note>
        );
    else
        body = (
            <div className={prefs.layout === 'compact' ? 'grid gap-3 lg:grid-cols-2 min-[1900px]:grid-cols-3' : 'space-y-3'}>
                {shown.map((d) => (
                    <SmokeCard key={d.id} device={d} range={range} compact={prefs.layout === 'compact'} top={shared} lossColumns={prefs.lossColumns} onTop={onTop} onZoom={zoom} />
                ))}
            </div>
        );

    return (
        <div className="animate-rise space-y-3.5 rounded-2xl bg-white/[0.02] p-3 ring-1 ring-inset ring-white/[0.06] sm:p-4">
            {!saved && (
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-emerald-500/10 px-3.5 py-2.5 text-sm text-white/85 ring-1 ring-emerald-400/30">
                    This smokeshow isn't saved in this browser.
                    <button type="button" onClick={onKeep} className="rounded-full bg-emerald-500 px-4 py-1.5 text-sm font-semibold text-emerald-950 hover:bg-emerald-400 max-sm:min-h-11">
                        Save to this browser
                    </button>
                </div>
            )}

            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    <h2 className="truncate text-base font-semibold text-white/90">{show.name}</h2>
                    <p className="text-xs text-white/45 first-letter:uppercase">{describeScope(show.scope, maps)}</p>
                </div>
                <div className="flex flex-wrap items-center gap-2 max-sm:w-full">
                    <div className="max-sm:w-full">
                        <Segments label="Range" options={RANGES.map((r) => ({ value: r.key, label: r.key }))} value={range.preset} onChange={pickRange} />
                    </div>
                    <div className={group}>
                        <button type="button" onClick={() => step(-1)} title="Earlier" aria-label="Earlier" className="rounded-full p-2.5 text-white/55 hover:bg-white/5 hover:text-white/85 md:p-1">
                            <CaretLeft weight="bold" className="h-3.5 w-3.5" />
                        </button>
                        <button type="button" onClick={() => step(1)} disabled={range.live} title="Later" aria-label="Later" className="rounded-full p-2.5 text-white/55 hover:bg-white/5 hover:text-white/85 disabled:opacity-30 md:p-1">
                            <CaretRight weight="bold" className="h-3.5 w-3.5" />
                        </button>
                    </div>
                    <div className="flex">
                        <button type="button" onClick={() => void copyLink()} title="Copy link" aria-label="Copy link" className={iconBtn}>
                            <LinkSimple weight="bold" className="h-4 w-4" />
                        </button>
                        {saved && (
                            <>
                                <button type="button" onClick={onEdit} title="Edit" aria-label="Edit smokeshow" className={iconBtn}>
                                    <PencilSimple weight="bold" className="h-4 w-4" />
                                </button>
                                <button type="button" onClick={onDelete} title="Delete" aria-label="Delete smokeshow" className={`${iconBtn} hover:bg-rose-500/10 hover:text-rose-300`}>
                                    <Trash weight="bold" className="h-4 w-4" />
                                </button>
                            </>
                        )}
                    </div>
                </div>
            </div>

            {!range.live && (
                <div className="flex flex-wrap items-center gap-2 text-xs text-white/60">
                    <span className="font-mono text-[11px]">
                        {fmtStamp(range.from * 1000)} to {fmtStamp(range.to * 1000)}
                    </span>
                    {control.canGoBack && (
                        <button type="button" onClick={control.back} className={`${pager} flex items-center gap-1`}>
                            <ArrowUUpLeft weight="bold" className="h-3.5 w-3.5" /> Previous view
                        </button>
                    )}
                    <button type="button" onClick={() => control.setPreset(prefs.range)} className={pager}>
                        Back to now
                    </button>
                </div>
            )}

            <div className="flex flex-wrap items-center justify-between gap-3">
                <Legend />
                <div className="flex flex-wrap items-center gap-2">
                    <label className="flex items-center gap-2 text-xs text-white/50">
                        Sort
                        <select
                            value={prefs.sort}
                            title={SORTS.find((s) => s.value === prefs.sort)?.title}
                            onChange={(e) => {
                                setPrefs({ sort: e.target.value as SmokeSort });
                                setPage(0);
                            }}
                            className="rounded-full bg-white/[0.04] px-3 py-1.5 text-xs text-white/80 ring-1 ring-white/10 max-sm:min-h-11"
                        >
                            {SORTS.map((s) => (
                                <option key={s.value} value={s.value} className="bg-surface">
                                    {s.label}
                                </option>
                            ))}
                        </select>
                    </label>
                    <button
                        type="button"
                        aria-pressed={prefs.sameScale}
                        onClick={() => setPrefs({ sameScale: !prefs.sameScale })}
                        title="Give every graph on this page the same latency axis"
                        className={`rounded-full px-3 py-1.5 text-xs font-medium ring-1 max-sm:min-h-11 ${prefs.sameScale ? 'bg-white/10 text-white/90 ring-white/15' : 'text-white/50 ring-white/10 hover:text-white/80'}`}
                    >
                        Same scale
                    </button>
                    <button
                        type="button"
                        aria-pressed={prefs.lossColumns}
                        onClick={() => setPrefs({ lossColumns: !prefs.lossColumns })}
                        title="Show a faint column behind each step with packet loss"
                        className={`rounded-full px-3 py-1.5 text-xs font-medium ring-1 max-sm:min-h-11 ${prefs.lossColumns ? 'bg-white/10 text-white/90 ring-white/15' : 'text-white/50 ring-white/10 hover:text-white/80'}`}
                    >
                        Loss columns
                    </button>
                    <div className="hidden lg:block">
                        <Segments<SmokeLayout>
                            label="Layout"
                            options={[
                                { value: 'rows', label: 'One per row' },
                                { value: 'compact', label: 'Compact' },
                            ]}
                            value={prefs.layout}
                            onChange={(layout) => setPrefs({ layout })}
                        />
                    </div>
                </div>
            </div>

            {failed && ranked && <p className="text-xs text-amber-300/80">Couldn't work out the order, so these are by name.</p>}
            {silent > 0 && (
                <p className="text-xs text-white/50">
                    {silent} {silent === 1 ? 'device' : 'devices'} with no replies in this range {silent === 1 ? 'is' : 'are'} listed last.
                </p>
            )}

            {body}

            {sorted.length > 0 && (
                <div className="flex flex-wrap items-center justify-between gap-3 text-xs text-white/60">
                    <div className="flex items-center gap-2">
                        <span>Devices per page</span>
                        <Segments
                            label="Devices per page"
                            options={PAGE_SIZES.map((n) => ({ value: n, label: String(n) }))}
                            value={prefs.perPage}
                            onChange={(perPage) => {
                                setPage(Math.floor((at * prefs.perPage) / perPage)); // keep the first device in view
                                setPrefs({ perPage });
                            }}
                        />
                    </div>
                    <div className="flex items-center gap-2.5">
                        <span className="tabular-nums">
                            {at * prefs.perPage + 1} to {at * prefs.perPage + shown.length} of {sorted.length} {sorted.length === 1 ? 'device' : 'devices'}
                        </span>
                        <button type="button" onClick={() => setPage(at - 1)} disabled={at === 0} className={pager}>
                            Previous
                        </button>
                        <button type="button" onClick={() => setPage(at + 1)} disabled={at >= pages - 1} className={pager}>
                            Next
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}

function Note({ children }: { children: ReactNode }) {
    return <div className="grid h-60 place-items-center text-center text-sm text-white/50">{children}</div>;
}

function Legend() {
    return (
        <div className="flex min-w-0 flex-[1_1_26rem] flex-wrap gap-x-3.5 gap-y-1.5 text-[11px] text-white/65">
            <span className="text-white/45">Median, coloured by packet loss</span>
            {LOSS_BANDS.map((b) => (
                <span key={b.label} className="flex items-center gap-1.5">
                    <span aria-hidden className="h-[3px] w-4 rounded" style={{ backgroundColor: b.color }} />
                    {b.label}
                </span>
            ))}
            <span className="flex items-center gap-1.5">
                <span aria-hidden className="h-2.5 w-3 rounded-[2px] bg-rose-500/40" />
                no replies
            </span>
            <span className="flex items-center gap-1.5" title="How far the readings in each step spread: darkest where most of them fell. The faint edge is worked out from jitter, or is the lowest and highest reading over longer ranges.">
                <span aria-hidden className="h-2.5 w-4 rounded-[2px] bg-white/30" />
                smoke: spread of readings
            </span>
        </div>
    );
}
