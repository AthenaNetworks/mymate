import { Fragment, useCallback, useEffect, useMemo, useState, type ReactNode } from 'react';
import { ArrowUUpLeft, CaretDown, CaretLeft, CaretRight, LinkSimple, PencilSimple, Plus, Trash, Wind } from '@phosphor-icons/react';
import { ConfirmDialog } from '../../../components/Dialog';
import { copyText } from '../../../lib/copyText';
import { describeScope, toCombination, type FullScope } from '../../../lib/scope';
import { pushToast } from '../../../lib/toast';
import { useMaps } from '../../maps/api/maps';
import { fmtStamp } from '../../device-page/lib/format';
import { queryHref, setQuery, useLocationHref } from '../../device-page/lib/location';
import { useGraphRange } from '../../device-page/lib/range';
import { sortDevices, useSmokeDevices, useSmokeMenu, useSmokeRanks } from '../api/smokeshow';
import { customQuery, keepWorst, lastWorst, placeKey, placeName, placeQuery, readPlace, worstOf, type Place } from '../lib/place';
import { behind, plainRow, topologyRows, type SmokeRow } from '../lib/rows';
import { LOSS_BANDS } from '../lib/smoke';
import {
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
import { OpenLink } from './OpenLink';
import { SmokeCard } from './SmokeCard';
import { SmokeMenu } from './SmokeMenu';
import { SmokeStrip, StripHeader } from './SmokeStrip';
import { SmokeshowEditor } from './SmokeshowEditor';

const iconBtn = 'grid h-11 w-11 place-items-center rounded-lg text-white/50 hover:bg-white/5 hover:text-white/85 md:h-8 md:w-8';
const pager = 'rounded-full px-3.5 py-1.5 text-xs text-white/75 ring-1 ring-white/10 hover:bg-white/5 disabled:opacity-35 max-sm:min-h-11';
const group = 'flex items-center gap-0.5 rounded-full bg-white/5 p-0.5 ring-1 ring-white/10';
/** Graphs drawn before "Show more". Each only loads once it's near the screen. */
const AT_ONCE = 100;
const ignoreTop = () => undefined;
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
                    className={`min-w-9 flex-auto whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-medium transition-colors max-sm:min-h-10 ${o.value === value ? 'bg-white/10 text-white/90 ring-1 ring-white/15' : 'text-white/50 hover:text-white/80'}`}
                >
                    {o.label}
                </button>
            ))}
        </div>
    );
}

/**
 * Smokeshow (/smokeshow): Smokeping-style latency graphs. The menu opens any site or map, in the
 * order of its topology, a few quick views, and custom ones: a name and a filter, saved in this
 * browser. The URL carries what's open with the range (a custom one's name and filter too), so a
 * copied link opens the same graphs for someone else.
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

    const { data: menu, isError: menuFailed } = useSmokeMenu();
    const asked = readPlace(params.get('view'));
    const found = useMemo(() => (asked ? null : showFromUrl(params, shows)), [asked === null, params, shows]);
    const show = found?.show ?? null;
    const place: Place | null = asked ?? (found ? null : { kind: 'quick', id: lastWorst() });
    const worstId = worstOf(asked)?.id;
    useEffect(() => {
        if (worstId) keepWorst(worstId);
    }, [worstId]);
    const [picking, setPicking] = useState(false); // the menu, on a phone

    const select = (s: Smokeshow) => {
        setPicking(false);
        setQuery(customQuery(s), { push: true });
    };
    const openPlace = (p: Place, below?: number) => {
        setPicking(false);
        setQuery(placeQuery(p, below ?? null), { push: true });
    };

    // Keep the URL complete, so copying it from the address bar works as well as Copy link does.
    const missing = useMemo(() => {
        const patch: Record<string, string> = {};
        if (found?.saved) {
            for (const [k, v] of Object.entries(showQuery(found.show))) if (params.get(k) !== v) patch[k] = v;
        }
        if (place && !params.has('view')) patch.view = placeKey(place);
        if (!params.has('range') && !params.has('from')) patch.range = prefs.range;
        return Object.keys(patch).length > 0 ? patch : null;
    }, [found, place, params, prefs.range]);
    useEffect(() => {
        if (missing) setQuery(missing);
    }, [missing]);

    function finishEdit(name: string, scope: Smokeshow['scope']) {
        const target = shows.find((s) => editing !== 'new' && s.id === editing?.id);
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
        const known = editing !== 'new' && shows.some((s) => s.id === editing.id);
        return (
            <div className="h-full overflow-y-auto p-4 sm:p-6 lg:p-8">
                <div className="animate-rise">
                    <h1 className="mb-4 px-1 text-lg font-bold tracking-tight text-white">{known ? 'Edit custom view' : 'New custom view'}</h1>
                    <SmokeshowEditor initial={editing === 'new' ? null : editing} onSave={finishEdit} onCancel={() => setEditing(null)} />
                </div>
            </div>
        );
    }

    const name = show?.name ?? (place && placeName(place, menu));
    const current = show?.id ?? (place ? placeKey(place) : '');
    const heading = show ? 'Custom' : { site: 'Site', map: 'Map', device: 'Device', quick: 'Quick view' }[place?.kind ?? 'quick'];

    return (
        <div className="flex h-full flex-col overflow-hidden p-4 sm:p-6 lg:p-8">
            <header className="mb-4 flex items-center justify-between gap-3 sm:mb-6">
                <div className="flex min-w-0 items-center gap-3">
                    <span className="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-emerald-500/15 text-emerald-300 ring-1 ring-emerald-400/20">
                        <Wind weight="light" className="h-5 w-5" />
                    </span>
                    <div className="min-w-0">
                        <h1 className="text-lg font-bold tracking-tight text-white">Smokeshow</h1>
                        <p className="truncate text-xs text-white/40">Latency and packet loss</p>
                    </div>
                </div>
                <button
                    onClick={() => setEditing('new')}
                    aria-label="New custom view"
                    title="Choose any devices. Custom views are saved in this browser."
                    className="flex h-11 w-11 shrink-0 items-center justify-center gap-1.5 rounded-full bg-emerald-500 text-sm font-semibold text-emerald-950 hover:bg-emerald-400 sm:h-auto sm:w-auto sm:px-3.5 sm:py-1.5"
                >
                    <Plus weight="bold" className="h-4 w-4" /> <span className="hidden sm:inline">New custom view</span>
                </button>
            </header>

            <button
                type="button"
                aria-expanded={picking}
                onClick={() => setPicking(!picking)}
                className="mb-3 flex w-full shrink-0 items-center gap-3 rounded-xl bg-white/5 px-3.5 py-2 text-left text-white ring-1 ring-white/10 md:hidden"
            >
                <span className="min-w-0 flex-1">
                    <span className="block text-[11px] text-white/45">{heading}</span>
                    <span className="block truncate text-base font-semibold">{name ?? 'Choose'}</span>
                </span>
                <CaretDown weight="bold" className={`h-4 w-4 transition-transform ${picking ? 'rotate-180' : ''}`} />
            </button>

            <div className="flex min-h-0 flex-1 gap-6">
                <aside aria-label="Smokeshows" className={`overflow-y-auto md:block md:w-60 md:shrink-0 ${picking ? 'w-full' : 'hidden'}`}>
                    <SmokeMenu menu={menu} failed={menuFailed} shows={shows} unsaved={found && !found.saved ? found.show : null} current={current} onShow={select} onPlace={openPlace} />
                </aside>
                <main className={`min-w-0 flex-1 overflow-y-auto ${picking ? 'max-md:hidden' : ''}`}>
                    <Show
                        key={`${current}:${show ? JSON.stringify(show.scope) : ''}`}
                        of={show ? show.scope : (place as Place)}
                        name={name}
                        saved={found ? found.saved : null}
                        params={params}
                        prefs={prefs}
                        setPrefs={setPrefs}
                        onEdit={() => show && setEditing(show)}
                        onDelete={() => show && setDeleting(show)}
                        onKeep={() => show && keepLinked(show)}
                        onCustom={(title, scope) => setEditing({ id: 'draft', name: title, scope })}
                    />
                </main>
            </div>

            {deleting && (
                <ConfirmDialog
                    title="Delete custom view"
                    icon={<Trash weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Delete custom view <span className="font-semibold text-white/85">"{deleting.name}"</span>? The devices and their history stay.
                        </>
                    }
                    confirmLabel="Delete custom view"
                    tone="danger"
                    onConfirm={() => remove(deleting)}
                    onClose={() => setDeleting(null)}
                />
            )}
        </div>
    );
}

/** The graphs of what's open: its controls, then a strip or a graph for each device. Mounted afresh for each. */
function Show({
    of,
    name: givenName,
    saved,
    params,
    prefs,
    setPrefs,
    onEdit,
    onDelete,
    onKeep,
    onCustom,
}: {
    of: Place | FullScope;
    name: string | null;
    /** Whether this custom smokeshow is saved here; null for a place. */
    saved: boolean | null;
    params: URLSearchParams;
    prefs: SmokePrefs;
    setPrefs: (patch: Partial<SmokePrefs>) => void;
    onEdit: () => void;
    onDelete: () => void;
    onKeep: () => void;
    onCustom: (name: string, scope: FullScope) => void;
}) {
    const { data: maps } = useMaps();
    const control = useGraphRange(params);
    const { range } = control;
    const span = range.to - range.from;
    const [limit, setLimit] = useState(AT_ONCE);
    const [opened, setOpened] = useState<ReadonlySet<string>>(new Set()); // unfolded runs of alike devices
    const [full, setFull] = useState<ReadonlySet<string>>(new Set()); // strips with their full graph open
    const flip = (set: ReadonlySet<string>, key: string) => new Set(set.has(key) ? [...set].filter((k) => k !== key) : [...set, key]);

    const place = 'kind' in of ? of : null;
    const { data, error } = useSmokeDevices(of);
    const name = data?.name ?? givenName ?? '';
    const below = Number(params.get('below')) || null;
    const focus = data?.devices.find((d) => d.id === below) ?? null;
    const devices = useMemo(() => (data ? (focus ? behind(data.devices, focus.id) : data.devices) : undefined), [data, focus]);

    // Sites and maps keep one order, custom smokeshows and quick views another. "Worst right now"
    // always opens in its own.
    const worst = worstOf(place);
    const isWorst = worst !== undefined;
    const byPlace = place !== null && place.kind !== 'quick';
    const [worstSort, setWorstSort] = useState<SmokeSort>('now');
    const sort = isWorst ? worstSort : byPlace ? prefs.placeSort : prefs.sort;
    const pickSort = (v: SmokeSort) => {
        if (isWorst) setWorstSort(v);
        else setPrefs(byPlace ? { placeSort: v } : { sort: v });
        setLimit(AT_ONCE);
    };

    const ids = useMemo(() => (devices ?? []).map((d) => d.id).sort((a, b) => a - b), [devices]);
    const ranked = sort === 'worst' || sort === 'latency' || sort === 'jitter';
    const { ranks, failed, done } = useSmokeRanks(ids, range, ranked);
    const topology = sort === 'topology';
    const rows = useMemo<SmokeRow[]>(() => (topology ? topologyRows(devices ?? [], opened) : sortDevices(devices ?? [], ranks, sort).map(plainRow)), [devices, topology, opened, ranks, sort]);
    const silent = ranked && ranks ? ids.filter((id) => ranks.get(id)?.rtt === null).length : 0;
    const shown = rows.slice(0, limit);
    const looseCount = rows.filter((r) => r.loose).length;
    const strips = prefs.show === 'strips';
    const compact = prefs.show === 'compact';

    // Same scale: each graph reports the axis that suits it, and they all use the tallest.
    const [tops, setTops] = useState<Record<string, number | null>>({});
    const onTop = useCallback((key: string, top: number | null) => setTops((t) => (t[key] === top ? t : { ...t, [key]: top })), []);
    const shared = prefs.sameScale ? shown.reduce<number | null>((m, r) => (tops[r.key] == null ? m : Math.max(m ?? 0, tops[r.key] as number)), null) : null;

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
    }
    function step(dir: -1 | 1) {
        if (range.to + dir * span >= Date.now() / 1000) control.setPreset(prefs.range);
        else setWindow(range.from + dir * span, range.to + dir * span);
    }
    async function copyLink() {
        const ok = await copyText(window.location.href);
        pushToast(ok ? { title: 'Link copied', tone: 'info' } : { title: "Couldn't copy the link", detail: 'Copy it from the address bar instead.', tone: 'down' });
    }

    const status = (error as { response?: { status?: number } } | null)?.response?.status;
    const only = (r: SmokeRow) => (topology && r.hasBelow && r.device.id !== focus?.id ? { href: queryHref({ below: String(r.device.id) }), open: () => setQuery({ below: String(r.device.id) }, { push: true }) } : null);
    const fold = (r: SmokeRow) => () => setOpened(flip(opened, r.key));

    let body: ReactNode;
    if (error && !data) body = <Note>{status === 404 ? 'This is no longer here.' : status === 403 ? "Your account can't see this." : "Couldn't load the devices."}</Note>;
    else if (!devices) body = <Note>Loading...</Note>;
    else if (devices.length === 0) body = <Note>{place ? 'No devices here are pinged.' : "No devices match this view's filter."}</Note>;
    else if (ranked && !ranks && !failed)
        body = (
            <Note>
                Working out the order: {done} of {ids.length} devices
            </Note>
        );
    else
        body = (
            <div className={compact ? 'grid gap-3 lg:grid-cols-2 min-[1900px]:grid-cols-3' : strips ? 'space-y-1.5 max-sm:space-y-2.5 max-sm:[--smoke-indent:12px]' : 'space-y-3'}>
                {strips && <StripHeader range={range} />}
                {shown.map((r, i) => (
                    <Fragment key={r.key}>
                        {r.loose && !shown[i - 1]?.loose && (
                            <p className="col-span-full border-t border-white/10 pt-3 text-xs text-white/45 [&:first-child]:border-0">
                                <b className="mr-1.5 font-semibold text-white/75">Not placed ({looseCount})</b>
                                No parent or link is recorded, and the network doesn't show where {looseCount === 1 ? 'it is' : 'they are'}.
                            </p>
                        )}
                        {strips ? (
                            <>
                                <SmokeStrip row={r} range={range} top={shared} lossColumns={prefs.lossColumns} onTop={onTop} expanded={full.has(r.key)} onExpand={() => setFull(flip(full, r.key))} onFold={fold(r)} onOnly={only(r)} />
                                {full.has(r.key) && !r.group && <SmokeCard row={r} range={range} compact={false} top={null} lossColumns={prefs.lossColumns} onTop={ignoreTop} onZoom={zoom} />}
                            </>
                        ) : (
                            <SmokeCard row={r} place={topology} range={range} compact={compact} top={shared} lossColumns={prefs.lossColumns} onTop={onTop} onZoom={zoom} onFold={fold(r)} onOnly={only(r)} />
                        )}
                    </Fragment>
                ))}
            </div>
        );

    const count = devices ? `${devices.length} ${devices.length === 1 ? 'device' : 'devices'}` : '';
    const about = focus
        ? `${focus.name} and what's behind it, ${count}`
        : worst
          ? `${worst.of}: the ones losing the most packets over the last 30 minutes, then the slowest. Devices that are fully down are left out.`
          : place
            ? count
            : `${describeScope(of as FullScope, maps)}${count ? `, ${count}` : ''}`;
    /** A filter for what's open: the map or type itself where a filter can say it, else these devices. */
    const asCustom = (): FullScope => {
        const include =
            focus || place?.kind === 'site' || place?.kind === 'device'
                ? { device_ids: ids }
                : place?.kind === 'map'
                  ? { map_ids: [place.id], submaps: maps?.find((m) => m.id === place.id)?.device_count === 0 }
                  : { device_types: [place?.id === 'internet' ? ('internet' as const) : ('router' as const)] };
        return toCombination({ type: 'combination', include });
    };

    return (
        <div className="animate-rise space-y-3.5 rounded-2xl bg-white/[0.02] p-3 ring-1 ring-inset ring-white/[0.06] sm:p-4">
            {saved === false && (
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-emerald-500/10 px-3.5 py-2.5 text-sm text-white/85 ring-1 ring-emerald-400/30">
                    This smokeshow isn't saved in this browser.
                    <button type="button" onClick={onKeep} className="rounded-full bg-emerald-500 px-4 py-1.5 text-sm font-semibold text-emerald-950 hover:bg-emerald-400 max-sm:min-h-11">
                        Save to this browser
                    </button>
                </div>
            )}

            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="min-w-0">
                    {focus && (
                        <OpenLink href={queryHref({ below: null })} onOpen={() => setQuery({ below: null }, { push: true })} className="inline-block text-xs text-emerald-300 hover:text-emerald-200 max-sm:leading-9">
                            Back to all of {name}
                        </OpenLink>
                    )}
                    <h2 className="truncate text-base font-semibold text-white/90">{focus?.name ?? name}</h2>
                    <p className="text-xs text-white/45 first-letter:uppercase">{about}</p>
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
                        {place && !isWorst && devices && devices.length > 0 && (
                            <button
                                type="button"
                                onClick={() => onCustom(focus?.name ?? name, asCustom())}
                                title={focus || place.kind === 'site' || place.kind === 'device' ? 'Start a custom view with these devices. Ones added here later are not included.' : 'Start a custom view from this'}
                                className="whitespace-nowrap rounded-full px-3 py-1.5 text-xs font-medium text-white/60 ring-1 ring-white/10 hover:text-white/90 max-sm:min-h-11"
                            >
                                Save as custom
                            </button>
                        )}
                        {saved && (
                            <>
                                <button type="button" onClick={onEdit} title="Edit" aria-label="Edit custom view" className={iconBtn}>
                                    <PencilSimple weight="bold" className="h-4 w-4" />
                                </button>
                                <button type="button" onClick={onDelete} title="Delete" aria-label="Delete custom view" className={`${iconBtn} hover:bg-rose-500/10 hover:text-rose-300`}>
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
                        Order
                        <select value={sort} title={SORTS.find((s) => s.value === sort)?.title} onChange={(e) => pickSort(e.target.value as SmokeSort)} className="rounded-full bg-white/[0.04] px-3 py-1.5 text-xs text-white/80 ring-1 ring-white/10 max-sm:min-h-11">
                            {isWorst && (
                                <option value="now" className="bg-surface">
                                    Worst right now
                                </option>
                            )}
                            {SORTS.map((s) => (
                                <option key={s.value} value={s.value} className="bg-surface">
                                    {s.value === 'worst' && isWorst ? 'Worst over the range' : s.label}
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
                    <Segments<SmokeLayout>
                        label="Show"
                        options={[
                            { value: 'strips', label: 'Strips' },
                            { value: 'rows', label: 'Full graphs' },
                            { value: 'compact', label: 'Compact' },
                        ]}
                        value={prefs.show}
                        onChange={(v) => setPrefs({ show: v })}
                    />
                </div>
            </div>

            {failed && ranked && <p className="text-xs text-amber-300/80">Couldn't work out the order, so these are by name.</p>}
            {silent > 0 && (
                <p className="text-xs text-white/50">
                    {silent} {silent === 1 ? 'device' : 'devices'} with no replies in this range {silent === 1 ? 'is' : 'are'} listed last.
                </p>
            )}

            {body}

            {devices && rows.length > limit && (
                <div className="flex items-center justify-center gap-3 text-xs text-white/60">
                    {limit} of {rows.length} graphs
                    <button type="button" onClick={() => setLimit(limit + AT_ONCE)} className={pager}>
                        Show more
                    </button>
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
