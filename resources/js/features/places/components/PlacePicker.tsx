import { useEffect, useId, useMemo, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { Buildings, CaretDown, CaretRight, HardDrives, MagnifyingGlass, MapTrifold, SquaresFour, X, type Icon } from '@phosphor-icons/react';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { KIND_LABEL, recentPlaces, type PlaceKind, type ViewedPlace } from '../../../lib/place';
import { useMediaQuery } from '../../../lib/useMediaQuery';
import { useDebounced } from '../../devices/api/getDevices';
import { Sheet } from '../../maps/components/MapAvailabilityView';
import { usePlaces, usePlaceSearch, type PlaceCount, type PlaceInfo, type PlaceMap, type PlaceSite } from '../api/places';

/**
 * What the page is looking at: Everything, or one site, map or device. A button in the page's
 * heading that opens a list to choose from (a sheet on a phone), with a search over all three.
 * Apart from the page's filter, which narrows what's here.
 */

const ICONS: Record<PlaceKind, Icon> = { site: Buildings, map: MapTrifold, device: HardDrives };
/** Sites and maps listed before "Show all". */
const FOUND = 5;
const ALL_DEVICES = 200;

type Pick = (p: ViewedPlace | null) => void;

export function PlacePicker({ place, info, missing = false, onPick }: { place: ViewedPlace | null; info: PlaceInfo | undefined; missing?: boolean; onPick: Pick }) {
    const [open, setOpen] = useState(false);
    const phone = useMediaQuery('(max-width: 639px)');
    const root = useRef<HTMLDivElement>(null);
    const button = useRef<HTMLButtonElement>(null);
    const close = (refocus = true) => {
        setOpen(false);
        if (refocus) button.current?.focus();
    };
    const pick: Pick = (p) => {
        close();
        onPick(p);
    };

    useEffect(() => {
        if (!open || phone) return;
        const onDown = (e: PointerEvent) => {
            if (!root.current?.contains(e.target as Node)) setOpen(false);
        };
        window.addEventListener('pointerdown', onDown, true);
        return () => window.removeEventListener('pointerdown', onDown, true);
    }, [open, phone]);

    const KindIcon = place ? ICONS[place.kind] : SquaresFour;
    const name = place ? (info?.name ?? (missing ? 'Not found' : '...')) : 'Everything';
    const below = place?.kind === 'device' && !place.only;
    const list = <Choices place={place} info={info} onPick={pick} autoFocus={!phone} />;

    return (
        <div
            ref={root}
            className="relative min-w-0 max-sm:w-full"
            onKeyDown={(e) => {
                if (e.key === 'Escape' && open && !phone) {
                    e.stopPropagation();
                    close();
                }
            }}
        >
            <div className={`flex min-w-0 items-stretch rounded-xl bg-white/[0.04] ring-1 transition-colors ${open ? 'ring-2 ring-emerald-400/60' : 'ring-white/10'}`}>
                <button
                    ref={button}
                    type="button"
                    onClick={() => setOpen((o) => !o)}
                    aria-haspopup="dialog"
                    aria-expanded={open}
                    aria-label={`Viewing ${place ? `${KIND_LABEL[place.kind].toLowerCase()} ` : ''}${name}${below ? ' and everything below it' : ''}. Change`}
                    title={name}
                    className="flex min-h-9 min-w-0 flex-1 items-center gap-2.5 rounded-xl px-3 py-1.5 text-left hover:bg-white/[0.04] max-sm:min-h-[52px]"
                >
                    <KindIcon className={`h-[18px] w-[18px] shrink-0 ${place ? 'text-emerald-300' : 'text-white/60'}`} />
                    <span className="flex min-w-0 flex-1 items-baseline gap-2.5 max-sm:flex-col max-sm:gap-0">
                        {place && <span className="shrink-0 text-xs text-white/50">{KIND_LABEL[place.kind]}</span>}
                        <span className="max-w-[22rem] truncate text-[15px] font-semibold text-white max-sm:max-w-full">
                            {name}
                            {below && <span className="ml-2 text-xs font-normal text-white/50">+ below</span>}
                        </span>
                    </span>
                    <CaretDown className="h-3.5 w-3.5 shrink-0 text-white/50" />
                </button>
                {place && (
                    <button
                        type="button"
                        onClick={() => pick(null)}
                        aria-label="View everything"
                        title="View everything"
                        className="grid w-8 shrink-0 place-items-center rounded-r-xl border-l border-white/10 text-white/50 hover:bg-white/[0.04] hover:text-white/90 max-sm:w-12"
                    >
                        <X className="h-3.5 w-3.5" />
                    </button>
                )}
            </div>

            {open && !phone && (
                <div role="dialog" aria-label="Choose what to view" className="absolute left-0 top-full z-40 mt-2 w-96 rounded-2xl bg-surface p-2 shadow-[0_24px_60px_-16px_rgba(0,0,0,0.8)] ring-1 ring-white/15">
                    {list}
                </div>
            )}
            {open && phone && (
                <Sheet title="What to view" onClose={() => close()}>
                    {list}
                </Sheet>
            )}
        </div>
    );
}

/** Up and down move through the choices; from the search box, down goes to the first. */
function onArrows(e: KeyboardEvent<HTMLDivElement>) {
    if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
    const all = [...e.currentTarget.querySelectorAll<HTMLElement>('input, [data-choice]')];
    const at = all.indexOf(document.activeElement as HTMLElement);
    const next = all[at + (e.key === 'ArrowDown' ? 1 : -1)];
    if (next) {
        e.preventDefault();
        next.focus();
        next.scrollIntoView({ block: 'nearest' });
    }
}

function Choices({ place, info, onPick, autoFocus }: { place: ViewedPlace | null; info: PlaceInfo | undefined; onPick: Pick; autoFocus: boolean }) {
    const { data, isError } = usePlaces();
    const [text, setText] = useState('');
    const q = text.trim();
    const box = useRef<HTMLDivElement>(null);

    let body: ReactNode;
    if (q !== '') body = <Found key={q} q={q} places={data} onPick={onPick} />;
    else if (place?.kind === 'device' && info?.device) body = <ChosenDevice place={place} device={info.device} everything={data?.everything} sites={data?.sites} maps={data?.maps} onPick={onPick} />;
    else if (isError) body = <Note>The list couldn't be loaded. You can still type a device's name.</Note>;
    else if (!data) body = <Note>Loading...</Note>;
    else body = <Browse place={place} everything={data.everything} sites={data.sites} maps={data.maps} onPick={onPick} />;

    return (
        <div ref={box} onKeyDown={onArrows}>
            <label className="flex items-center gap-2.5 rounded-xl bg-white/[0.04] px-3 ring-1 ring-white/10 focus-within:ring-2 focus-within:ring-emerald-400/60">
                <MagnifyingGlass className="h-4 w-4 shrink-0 text-white/50" />
                <input
                    autoFocus={autoFocus}
                    value={text}
                    onChange={(e) => setText(e.target.value)}
                    onKeyDown={(e) => {
                        // Enter takes the first thing found.
                        if (e.key === 'Enter' && q !== '') box.current?.querySelector<HTMLElement>('[data-choice]')?.click();
                    }}
                    maxLength={100}
                    placeholder="Find a site, map or device"
                    aria-label="Find a site, map or device"
                    className="min-h-10 w-full bg-transparent text-sm text-white outline-none placeholder:text-white/40 max-sm:min-h-12 max-sm:text-base"
                />
            </label>
            <div className="mt-1.5 max-h-[min(34rem,calc(100vh-14rem))] overflow-y-auto max-sm:max-h-[58vh]">{body}</div>
        </div>
    );
}

function Browse({ place, everything, sites, maps, onPick }: { place: ViewedPlace | null; everything: PlaceCount; sites: PlaceSite[] | null; maps: PlaceMap[]; onPick: Pick }) {
    const [recent] = useState(() => recentPlaces().filter((r) => !(r.kind === place?.kind && r.id === place.id) && (r.kind !== 'site' || sites !== null)).slice(0, 4));
    const here = (kind: PlaceKind, id: number) => place?.kind === kind && place.id === id;
    return (
        <>
            <Choice icon={SquaresFour} name="Everything" count={everything} on={place === null} onClick={() => onPick(null)} />
            {recent.length > 0 && (
                <>
                    <Heading>Recent</Heading>
                    {recent.map((r) => (
                        <Choice key={`${r.kind}${r.id}`} icon={ICONS[r.kind]} name={r.name} note={KIND_LABEL[r.kind]} onClick={() => onPick({ kind: r.kind, id: r.id, only: false })} />
                    ))}
                </>
            )}
            {sites !== null && sites.length > 0 && (
                <Fold label="Sites" count={sites.length} startOpen={place?.kind !== 'map'}>
                    {sites.map((s) => (
                        <Choice key={s.id} icon={Buildings} name={s.name} count={s} on={here('site', s.id)} onClick={() => onPick({ kind: 'site', id: s.id, only: false })} />
                    ))}
                </Fold>
            )}
            {maps.length > 0 && (
                <Fold label="Maps" count={maps.length} startOpen={place?.kind === 'map' || !sites?.length}>
                    <MapChoices maps={maps} all={maps} here={(id) => here('map', id)} onPick={onPick} />
                </Fold>
            )}
            <Note>Type a name or address to find a device.</Note>
        </>
    );
}

/** Maps, each saying which map it's under. */
function MapChoices({ maps, all, here, onPick }: { maps: PlaceMap[]; all: PlaceMap[]; here?: (id: number) => boolean; onPick: Pick }) {
    const names = useMemo(() => new Map(all.map((m) => [m.id, m.name])), [all]);
    return maps.map((m) => {
        const parent = m.parent_map_id !== null ? names.get(m.parent_map_id) : undefined;
        return <Choice key={m.id} icon={MapTrifold} name={m.name} under={parent} count={m} on={here?.(m.id)} onClick={() => onPick({ kind: 'map', id: m.id, only: false })} />;
    });
}

const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

function Found({ q, places, onPick }: { q: string; places: { sites: PlaceSite[] | null; maps: PlaceMap[] } | undefined; onPick: Pick }) {
    const [allSites, setAllSites] = useState(false);
    const [allMaps, setAllMaps] = useState(false);
    const [allDevices, setAllDevices] = useState(false);
    const settled = useDebounced(q, 200);
    const { data, isError, isFetching } = usePlaceSearch(settled, allDevices ? ALL_DEVICES : FOUND);
    const low = q.toLowerCase();
    // Names that start with it first.
    const match = <T extends { name: string }>(list: T[]) =>
        list
            .filter((r) => r.name.toLowerCase().includes(low))
            .sort((a, b) => Number(b.name.toLowerCase().startsWith(low)) - Number(a.name.toLowerCase().startsWith(low)) || collator.compare(a.name, b.name));
    const sites = match(places?.sites ?? []);
    const maps = match(places?.maps ?? []);
    const devices = data?.data ?? [];
    const total = data?.meta.total ?? 0;
    const waiting = settled !== q || (isFetching && !data);

    return (
        <>
            {sites.length > 0 && (
                <>
                    <Heading count={sites.length}>Sites</Heading>
                    {(allSites ? sites : sites.slice(0, FOUND)).map((s) => (
                        <Choice key={s.id} icon={Buildings} name={s.name} count={s} onClick={() => onPick({ kind: 'site', id: s.id, only: false })} />
                    ))}
                    {!allSites && sites.length > FOUND && <ShowAll onClick={() => setAllSites(true)}>Show all {sites.length} sites</ShowAll>}
                </>
            )}
            {maps.length > 0 && (
                <>
                    <Heading count={maps.length}>Maps</Heading>
                    <MapChoices maps={allMaps ? maps : maps.slice(0, FOUND)} all={places?.maps ?? []} onPick={onPick} />
                    {!allMaps && maps.length > FOUND && <ShowAll onClick={() => setAllMaps(true)}>Show all {maps.length} maps</ShowAll>}
                </>
            )}
            {devices.length > 0 && (
                <>
                    <Heading count={total}>Devices</Heading>
                    {devices.map((d) => (
                        <Choice
                            key={d.id}
                            lead={<DeviceTypeBadge type={d.device_type} className="h-6 w-7" />}
                            name={d.name}
                            down={d.down ? 'down' : undefined}
                            note={d.mgmt_ip ?? undefined}
                            mono
                            onClick={() => onPick({ kind: 'device', id: d.id, only: false })}
                        />
                    ))}
                    {!allDevices && total > FOUND && <ShowAll onClick={() => setAllDevices(true)}>{total > ALL_DEVICES ? `Show the first ${ALL_DEVICES} devices` : `Show all ${total} devices`}</ShowAll>}
                </>
            )}
            {isError && <Note>Devices couldn't be searched.</Note>}
            {!isError && waiting && devices.length === 0 && <Note>Looking for devices...</Note>}
            {!isError && !waiting && sites.length + maps.length + devices.length === 0 && <Note>Nothing called "{q}".</Note>}
        </>
    );
}

/** A device is chosen: with or without what's below it, and the ways out of it. */
function ChosenDevice({
    place,
    device,
    everything,
    sites,
    maps,
    onPick,
}: {
    place: ViewedPlace;
    device: NonNullable<PlaceInfo['device']>;
    everything?: PlaceCount;
    sites?: PlaceSite[] | null;
    maps?: PlaceMap[];
    onPick: Pick;
}) {
    const n = device.below;
    const more = n - device.below_names.length;
    const names = ['itself', ...device.below_names];
    const withBelow = more > 0 ? `${names.join(', ')} and ${more} more` : names.length > 1 ? `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}` : '';
    const group = useId();
    const option = (only: boolean, title: string, note: string) => (
        <label className={`flex cursor-pointer items-start gap-3 rounded-lg px-3 py-2.5 max-sm:min-h-[52px] ${place.only === only ? 'bg-emerald-500/10' : 'hover:bg-white/[0.04]'}`}>
            <input type="radio" name={group} checked={place.only === only} onChange={() => onPick({ ...place, only })} className="mt-0.5 h-3.5 w-3.5 accent-emerald-500" />
            <span className="min-w-0">
                <span className="block text-[13px] text-white/90">{title}</span>
                <span className="block text-xs text-white/50">{note}</span>
            </span>
        </label>
    );
    return (
        <>
            <Heading>Viewing</Heading>
            <p className="flex items-center gap-2.5 px-3 py-1.5 text-[13px] text-white/90">
                <DeviceTypeBadge type={device.device_type} className="h-6 w-7" />
                <span className="min-w-0 flex-1 truncate">{device.name}</span>
                {device.down && <Down>down</Down>}
                <span className="font-mono text-[11px] text-white/50">{device.mgmt_ip}</span>
            </p>
            {option(false, 'With everything below it', n === 0 ? 'Nothing is below it' : `${n + 1} devices: ${withBelow}`)}
            {option(true, 'Only this device', '1 device')}
            <Heading>Change to</Heading>
            {device.site && (
                <Choice icon={Buildings} name={`Its site: ${device.site.name}`} count={sites?.find((s) => s.id === device.site?.id)} onClick={() => device.site && onPick({ kind: 'site', id: device.site.id, only: false })} />
            )}
            {device.maps.map((m) => (
                <Choice key={m.id} icon={MapTrifold} name={`Its map: ${m.name}`} count={maps?.find((x) => x.id === m.id)} onClick={() => onPick({ kind: 'map', id: m.id, only: false })} />
            ))}
            <Choice icon={SquaresFour} name="Everything" count={everything} onClick={() => onPick(null)} />
        </>
    );
}

// --- Pieces.

const headingClass = 'flex w-full items-center justify-between px-3 pb-1 pt-3 text-[11px] font-medium uppercase tracking-wider text-white/50';

function Heading({ children, count }: { children: ReactNode; count?: number }) {
    return (
        <p className={headingClass}>
            <span>{children}</span>
            {count !== undefined && <span>{count}</span>}
        </p>
    );
}

function Fold({ label, count, startOpen, children }: { label: string; count: number; startOpen: boolean; children: ReactNode }) {
    const [open, setOpen] = useState(startOpen);
    const Caret = open ? CaretDown : CaretRight;
    return (
        <>
            <button type="button" data-choice onClick={() => setOpen((o) => !o)} aria-expanded={open} className={`${headingClass} rounded-lg outline-none hover:text-white/80 focus-visible:bg-white/[0.06] max-sm:min-h-11`}>
                <span className="flex items-center gap-1.5">
                    <Caret className="h-3 w-3" />
                    {label}
                </span>
                <span>{count}</span>
            </button>
            {open && children}
        </>
    );
}

const Note = ({ children }: { children: ReactNode }) => <p className="px-3 py-3 text-xs text-white/50">{children}</p>;

const ShowAll = ({ onClick, children }: { onClick: () => void; children: ReactNode }) => (
    <button type="button" data-choice onClick={onClick} className="rounded-lg px-3 py-2 text-xs text-emerald-300 outline-none hover:underline focus-visible:bg-white/[0.06] max-sm:min-h-11">
        {children}
    </button>
);

const Down = ({ children }: { children: ReactNode }) => (
    <span className="flex shrink-0 items-center gap-1.5 text-xs text-rose-300">
        <span aria-hidden className="h-1.5 w-1.5 rounded-full bg-rose-500" />
        {children}
    </span>
);

function Choice({
    icon: ChoiceIcon,
    lead,
    name,
    under,
    count,
    note,
    down,
    mono = false,
    on = false,
    onClick,
}: {
    icon?: Icon;
    lead?: ReactNode;
    name: string;
    under?: string; // the map it's under
    count?: PlaceCount;
    note?: string;
    down?: string;
    mono?: boolean;
    on?: boolean;
    onClick: () => void;
}) {
    const isDown = down ?? (count && count.down > 0 ? `${count.down} down` : undefined);
    return (
        <button
            type="button"
            data-choice
            onClick={onClick}
            aria-current={on || undefined}
            title={under ? `${under} › ${name}` : name}
            className={`flex min-h-[34px] w-full items-center gap-2.5 rounded-lg px-3 py-1 text-left text-[13px] outline-none focus-visible:ring-1 focus-visible:ring-emerald-400/60 max-sm:min-h-11 max-sm:text-sm ${on ? 'bg-emerald-500/10 text-white' : 'text-white/85 hover:bg-white/[0.05] focus-visible:bg-white/[0.06]'}`}
        >
            {lead ?? (ChoiceIcon && <ChoiceIcon className={`h-4 w-4 shrink-0 ${on ? 'text-emerald-300' : 'text-white/50'}`} />)}
            <span className="min-w-0 flex-1 truncate">
                {name}
                {under && <span className="ml-2 text-xs text-white/40">in {under}</span>}
            </span>
            {isDown && <Down>{isDown}</Down>}
            {count && <span className="shrink-0 text-xs tabular-nums text-white/50">{count.count}</span>}
            {note && <span className={`shrink-0 text-white/50 ${mono ? 'font-mono text-[11px]' : 'text-xs'}`}>{note}</span>}
        </button>
    );
}
