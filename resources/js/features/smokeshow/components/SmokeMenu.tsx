import { useMemo, useState, type ReactNode } from 'react';
import { CaretDown, CaretRight, MagnifyingGlass } from '@phosphor-icons/react';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { useDebounced } from '../../devices/api/getDevices';
import { useSmokeSearch, type MenuEntry, type SmokeMenuData } from '../api/smokeshow';
import { queryHref } from '../../device-page/lib/location';
import { QUICK, WORST, customQuery, placeKey, placeQuery, type Place } from '../lib/place';
import type { Smokeshow } from '../lib/smokeshowStore';
import { OpenLink } from './OpenLink';

type MapEntry = SmokeMenuData['maps'][number];

const FOLD_KEY = 'mymate.smokeshow.menu.v1';

/** Which headings are open, kept in this browser: true or false once clicked, else its default. */
function useFolds() {
    const [folds, setFolds] = useState<Record<string, boolean>>(() => {
        try {
            const raw: unknown = JSON.parse(window.localStorage.getItem(FOLD_KEY) ?? '{}');
            return typeof raw === 'object' && raw !== null ? (raw as Record<string, boolean>) : {};
        } catch {
            return {};
        }
    });
    return {
        isOpen: (key: string, byDefault: boolean) => (typeof folds[key] === 'boolean' ? folds[key] : byDefault),
        set(key: string, open: boolean) {
            const next = { ...folds, [key]: open };
            setFolds(next);
            try {
                window.localStorage.setItem(FOLD_KEY, JSON.stringify(next));
            } catch {
                // blocked storage: it lasts until the page is closed
            }
        },
    };
}

/** Smokeshow's menu: custom smokeshows, quick views, maps under their parents and sites by kind. */
export function SmokeMenu({
    menu,
    failed,
    shows,
    unsaved,
    current,
    onShow,
    onPlace,
}: {
    menu: SmokeMenuData | undefined;
    failed: boolean;
    shows: Smokeshow[];
    /** A smokeshow opened from a link that isn't saved here. */
    unsaved: Smokeshow | null;
    /** The open smokeshow's id, or the open place's key. */
    current: string;
    onShow: (s: Smokeshow) => void;
    onPlace: (p: Place, below?: number) => void;
}) {
    const [text, setText] = useState('');
    const folds = useFolds();
    const q = text.trim();
    const custom = unsaved ? [unsaved, ...shows] : shows;

    const kidsOf = useMemo(() => {
        const ids = new Set(menu?.maps.map((m) => m.id));
        const out = new Map<number | null, MapEntry[]>();
        for (const m of menu?.maps ?? []) {
            const up = m.parent_map_id !== null && ids.has(m.parent_map_id) ? m.parent_map_id : null;
            out.set(up, [...(out.get(up) ?? []), m]);
        }
        return out;
    }, [menu]);
    // The maps above the open one, so it's in view.
    const above = useMemo(() => {
        const out = new Set<number>();
        const byId = new Map(menu?.maps.map((m) => [m.id, m]));
        let at = current.startsWith('map:') ? byId.get(Number(current.slice(4)))?.parent_map_id : null;
        while (at && !out.has(at)) {
            out.add(at);
            at = byId.get(at)?.parent_map_id;
        }
        return out;
    }, [menu, current]);

    const showItem = (s: Smokeshow) => (
        <Item key={s.id} current={s.id === current} title={s.name} href={queryHref(customQuery(s))} onClick={() => onShow(s)} extra={s === unsaved ? <span className="shrink-0 text-[10px] text-emerald-300/80">not saved</span> : null}>
            {mark(s.name, q)}
        </Item>
    );
    const placeItem = (p: Place, name: string, count: number | null, down = 0, level = 0) => (
        <Item key={placeKey(p)} current={placeKey(p) === current} level={level} count={count} down={down} title={name} href={queryHref(placeQuery(p))} onClick={() => onPlace(p)}>
            {mark(name, q)}
        </Item>
    );
    const mapItems = (up: number | null, level: number): ReactNode =>
        (kidsOf.get(up) ?? []).map((m) => {
            const kids = kidsOf.has(m.id);
            const key = `map:${m.id}`;
            const open = kids && (above.has(m.id) || folds.isOpen(key, false));
            return (
                <div key={m.id}>
                    <Item current={key === current} level={level} count={m.count} down={m.down} title={m.name} fold={kids ? { open, name: m.name, toggle: () => folds.set(key, !open) } : null} href={queryHref(placeQuery({ kind: 'map', id: m.id }))} onClick={() => onPlace({ kind: 'map', id: m.id })}>
                        {m.name}
                    </Item>
                    {open && mapItems(m.id, level + 1)}
                </div>
            );
        });

    const section = (key: string, label: string, count: number, body: ReactNode) => {
        const open = q !== '' || folds.isOpen(key, true);
        return (
            <section>
                <button
                    type="button"
                    aria-expanded={open}
                    disabled={q !== ''}
                    onClick={() => folds.set(key, !open)}
                    className="flex w-full items-center gap-1.5 rounded-lg px-1.5 py-1.5 text-left text-[11px] font-semibold uppercase tracking-wider text-white/45 enabled:hover:bg-white/[0.03] max-md:min-h-11"
                >
                    {open ? <CaretDown weight="bold" className="h-3 w-3" /> : <CaretRight weight="bold" className="h-3 w-3" />}
                    <span className="flex-1">{label}</span>
                    <span className="pr-1 font-medium tabular-nums tracking-normal">{count}</span>
                </button>
                {open && body}
            </section>
        );
    };

    let body: ReactNode;
    if (q !== '') {
        const has = (name: string) => name.toLowerCase().includes(q.toLowerCase());
        const mine = custom.filter((s) => has(s.name));
        const quick = QUICK.filter((v) => has(v.label));
        const maps = (menu?.maps ?? []).filter((m) => has(m.name));
        const sites = (menu?.kinds ?? []).flatMap((k) => k.sites).filter((s) => has(s.name));
        body = (
            <>
                {mine.length > 0 && section('custom', 'Custom', mine.length, mine.map(showItem))}
                {quick.length > 0 && section('quick', 'Quick views', quick.length, quick.map((v) => placeItem({ kind: 'quick', id: v.id }, v.label, menu?.quick[v.id] ?? null)))}
                {maps.length > 0 && section('maps', 'Maps', maps.length, maps.map((m) => placeItem({ kind: 'map', id: m.id }, m.name, m.count, m.down)))}
                {sites.length > 0 && section('sites', 'Sites', sites.length, sites.map((s) => placeItem({ kind: 'site', id: s.id }, s.name, s.count, s.down)))}
                <FoundDevices q={q} other={mine.length + quick.length + maps.length + sites.length > 0} onPlace={onPlace} />
            </>
        );
    } else {
        const kinds = menu?.kinds ?? [];
        const others = QUICK.filter((v) => !WORST.some((w) => w.id === v.id));
        const worstOpen = folds.isOpen('worst', true);
        const foldWorst = () => folds.set('worst', !worstOpen);
        const site = (s: MenuEntry, level: number) => placeItem({ kind: 'site', id: s.id }, s.name, s.count, s.down, level);
        body = (
            <>
                {section(
                    'custom',
                    'Custom',
                    custom.length,
                    custom.length > 0 ? custom.map(showItem) : <p className="px-2.5 pb-1 text-xs text-white/45">None yet. New custom view makes one from any devices.</p>,
                )}
                {section(
                    'quick',
                    'Quick views',
                    others.length + 1,
                    <>
                        <Item count={WORST.length} fold={{ open: worstOpen, name: 'Worst right now', toggle: foldWorst }} onClick={foldWorst} expanded={worstOpen}>
                            Worst right now
                        </Item>
                        {worstOpen && WORST.map((v) => placeItem({ kind: 'quick', id: v.id }, v.label, null, 0, 1))}
                        {others.map((v) => placeItem({ kind: 'quick', id: v.id }, v.label, menu?.quick[v.id] ?? null))}
                    </>,
                )}
                {menu && menu.maps.length > 0 && section('maps', 'Maps', menu.maps.length, mapItems(null, 0))}
                {kinds.length > 0 &&
                    section(
                        'sites',
                        'Sites',
                        kinds.reduce((n, k) => n + k.sites.length, 0),
                        kinds.length === 1
                            ? kinds[0].sites.map((s) => site(s, 0))
                            : kinds.map((k) => {
                                  const key = `kind:${k.key}`;
                                  const open = folds.isOpen(key, k.sites.some((s) => `site:${s.id}` === current));
                                  const toggle = () => folds.set(key, !open);
                                  return (
                                      <div key={k.key}>
                                          <Item count={k.sites.length} fold={{ open, name: k.label, toggle }} onClick={toggle} expanded={open}>
                                              {k.label}
                                          </Item>
                                          {open && k.sites.map((s) => site(s, 1))}
                                      </div>
                                  );
                              }),
                    )}
                {failed && !menu && <p className="px-2.5 text-xs text-amber-300/80">Couldn't load the maps and sites.</p>}
            </>
        );
    }

    return (
        <div className="space-y-2.5 p-px">
            <label className="flex items-center gap-2 rounded-xl bg-white/[0.03] px-3 text-white/45 ring-1 ring-white/10 focus-within:ring-2 focus-within:ring-emerald-400/60">
                <MagnifyingGlass weight="bold" className="h-3.5 w-3.5 shrink-0" />
                <input
                    type="search"
                    value={text}
                    onChange={(e) => setText(e.target.value)}
                    aria-label="Find a map, site or device"
                    placeholder="Find a map, site or device"
                    className="h-9 min-w-0 flex-1 bg-transparent text-[13px] text-white outline-none placeholder:text-white/40 max-md:h-11 max-md:text-base"
                />
            </label>
            {body}
        </div>
    );
}

function FoundDevices({ q, other, onPlace }: { q: string; other: boolean; onPlace: (p: Place, below?: number) => void }) {
    const asked = useDebounced(q);
    const { data, isError } = useSmokeSearch(asked);
    if (q.length < 2) return null;
    if (isError) return <p className="px-2.5 text-xs text-amber-300/80">Couldn't search the devices.</p>;
    if (!data || asked !== q) return <p className="px-2.5 text-xs text-white/45">Looking for devices...</p>;
    if (data.data.length === 0) return other ? null : <p className="px-2.5 text-xs text-white/45">Nothing found.</p>;
    return (
        <section>
            <h3 className="px-2.5 py-1.5 text-[11px] font-semibold uppercase tracking-wider text-white/45">Devices</h3>
            {data.data.map((d) => {
                const place: Place = d.site ? { kind: 'site', id: d.site.id } : { kind: 'device', id: d.id };
                const below = d.site ? d.id : undefined;
                return (
                    <Item key={d.id} href={queryHref(placeQuery(place, below))} onClick={() => onPlace(place, below)} extra={<DeviceTypeBadge type={d.device_type} className="h-5 w-8" />}>
                        {mark(d.name, q)}
                        {d.site && <span className="block truncate text-[11px] font-normal text-white/45">{d.site.name}</span>}
                    </Item>
                );
            })}
            {data.meta.more && <p className="px-2.5 pt-1 text-xs text-white/45">There are more. Type more of the name.</p>}
        </section>
    );
}

function Item({
    children,
    current = false,
    level = 0,
    count = null,
    down = 0,
    fold = null,
    expanded,
    extra = null,
    title,
    href,
    onClick,
}: {
    children: ReactNode;
    current?: boolean;
    level?: number;
    count?: number | null;
    down?: number;
    fold?: { open: boolean; name: string; toggle: () => void } | null;
    /** Set when clicking the item itself only folds it. */
    expanded?: boolean;
    extra?: ReactNode;
    title?: string;
    /** What a new tab opens. Left out when it only folds. */
    href?: string;
    onClick: () => void;
}) {
    const caret = fold && (fold.open ? <CaretDown weight="bold" className="h-3 w-3" /> : <CaretRight weight="bold" className="h-3 w-3" />);
    const look = `flex min-w-0 flex-1 items-center gap-2 py-1.5 pr-2.5 text-left max-md:min-h-11 ${fold ? 'pl-1' : 'pl-2.5'}`;
    const inner = (
        <>
            {expanded !== undefined && caret}
            <span className={`min-w-0 flex-1 truncate ${current ? 'font-semibold' : ''}`}>{children}</span>
            {down > 0 && (
                <span className="flex shrink-0 items-center gap-1 text-[11px] text-rose-300">
                    <span aria-hidden className="h-1.5 w-1.5 rounded-full bg-rose-500" />
                    {down} down
                </span>
            )}
            {extra}
            {count !== null && <span className="shrink-0 text-[11px] tabular-nums text-white/45">{count}</span>}
        </>
    );
    return (
        <div className={`flex items-center rounded-lg text-[13px] transition-colors ${current ? 'bg-white/[0.06] text-white ring-1 ring-white/10' : 'text-white/65 hover:bg-white/[0.03] hover:text-white/90'}`} style={{ paddingLeft: level * 14 }}>
            {fold && expanded === undefined && (
                <button type="button" onClick={fold.toggle} aria-expanded={fold.open} aria-label={`Maps under ${fold.name}`} className="grid h-8 w-6 shrink-0 place-items-center max-md:h-11 max-md:w-9">
                    {caret}
                </button>
            )}
            {href ? (
                <OpenLink href={href} onOpen={onClick} title={title} aria-current={current ? 'true' : undefined} className={look}>
                    {inner}
                </OpenLink>
            ) : (
                <button type="button" onClick={onClick} title={title} aria-expanded={expanded} className={look}>
                    {inner}
                </button>
            )}
        </div>
    );
}

/** The part of a name that was searched for, highlighted. */
function mark(name: string, q: string): ReactNode {
    const at = q === '' ? -1 : name.toLowerCase().indexOf(q.toLowerCase());
    if (at < 0) return name;
    return (
        <>
            {name.slice(0, at)}
            <mark className="rounded-sm bg-emerald-500/30 text-white">{name.slice(at, at + q.length)}</mark>
            {name.slice(at + q.length)}
        </>
    );
}
