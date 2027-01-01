import { useEffect, type ReactNode } from 'react';
import { mapPath, navigateTo } from '../../../lib/shellStore';
import { forgetPlace, rememberPlace, viewedHref, viewedQuery, type ViewedPlace } from '../../../lib/place';
import { describeScope, type FullScope } from '../../../lib/scope';
import { devicePath, setQuery } from '../../device-page/lib/location';
import { useCurrentUser } from '../../auth/api/auth';
import { useMaps } from '../../maps/api/maps';
import { sentence } from '../../availability/components/AvailabilityControls';
import { EVENT_RANGES } from '../../device-page/api/devicePage';
import { isMissing, usePlace, type PlaceInfo } from '../api/places';
import { PlacePicker } from './PlacePicker';

export type PlacePage = 'availability' | 'outages';
const TITLE: Record<PlacePage, string> = { availability: 'Availability', outages: 'Outages' };

/** The chosen place's details, kept in the Recent list once they're known to be there. */
export function useViewedPlace(page: PlacePage, place: ViewedPlace | null): { info: PlaceInfo | undefined; missing: boolean } {
    const { data, error } = usePlace(place);
    const info = place && data && data.type === place.kind && data.id === place.id ? data : undefined;
    const missing = place !== null && isMissing(error);
    useEffect(() => {
        document.title = info ? `${TITLE[page]} - ${info.name}` : TITLE[page];
        if (info) rememberPlace({ kind: info.type, id: info.id, name: info.name });
    }, [page, info?.type, info?.id, info?.name]);
    useEffect(() => {
        if (missing && place) forgetPlace(place);
    }, [missing, place?.kind, place?.id]);
    return { info, missing };
}

/** Point the current page at a place (null: everything), as a step Back undoes. */
function goTo(page: PlacePage, p: ViewedPlace | null) {
    // The filter and the list's own choices belong to what was being viewed.
    setQuery({ ...viewedQuery(p), scope: null, ...(page === 'availability' ? { submaps: null, list: null, group: null } : {}) }, { push: true });
}

/** The page's heading: its name, the picker, the page's own controls, and where else this place can be looked at. */
export function PlaceHeading({ page, place, info, missing, range, children }: { page: PlacePage; place: ViewedPlace | null; info: PlaceInfo | undefined; missing?: boolean; range: string; children?: ReactNode }) {
    return (
        <header>
            <div className="flex flex-wrap items-center gap-3">
                <h1 className="text-xl font-semibold tracking-tight text-white">{TITLE[page]}</h1>
                <div className="flex min-w-0 max-sm:order-last max-sm:w-full">
                    <PlacePicker place={place} info={info} missing={missing} onPick={(p) => goTo(page, p)} />
                </div>
                <div className="ml-auto flex flex-wrap items-center gap-2.5">{children}</div>
            </div>
            {place && info && <PlaceLinks page={page} place={place} info={info} range={range} />}
        </header>
    );
}

function PlaceLinks({ page, place, info, range }: { page: PlacePage; place: ViewedPlace; info: PlaceInfo; range: string }) {
    const { data: me } = useCurrentUser();
    // Both pages have these ranges; Outages has some Availability doesn't.
    const same: Record<string, string> = (EVENT_RANGES as readonly string[]).includes(range) ? { range } : {};
    const links: { label: string; href: string }[] = [
        page === 'availability' ? { label: 'Outages', href: viewedHref('/outages', place, same) } : { label: 'Availability', href: viewedHref('/availability', place, same) },
    ];
    links.push({ label: 'Smokeshow', href: viewedHref('/smokeshow', { ...place, only: false }) });
    // A topology check names devices from the whole site, so a restricted operator has no Topologies.
    if (me && !me.restricted) links.push({ label: 'Topology', href: `/topologies/${place.kind}/${place.id}` });
    if (place.kind === 'site') links.push({ label: 'Site page', href: `/sites/${place.id}` });
    if (place.kind === 'map') links.push({ label: 'Map', href: mapPath(place.id, info.name) });
    if (place.kind === 'device') links.push({ label: 'Device page', href: devicePath(place.id) });
    return (
        <nav aria-label={`${info.name} elsewhere`} className="mt-2 flex flex-wrap items-center gap-x-3.5 gap-y-1 text-xs text-white/50">
            <span className="max-w-[20rem] truncate">{info.name} in</span>
            {links.map((l) => (
                <a
                    key={l.label}
                    href={l.href}
                    onClick={(e) => {
                        if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return; // a new tab or window
                        e.preventDefault();
                        navigateTo(l.href);
                    }}
                    className="text-emerald-300 hover:underline max-sm:py-1.5"
                >
                    {l.label}
                </a>
            ))}
        </nav>
    );
}

const WHOLE: Record<ViewedPlace['kind'], string> = { site: 'the whole site', map: 'the whole map', device: 'all of it' };

/** At a place the reader's usual filter starts off: says so, and turns it on for here. */
export function UsualFilterNote({ place, scope, onUse }: { place: ViewedPlace; scope: FullScope; onUse: () => void }) {
    const { data: maps } = useMaps();
    return (
        <p className="text-xs text-white/50">
            Your usual filter ({describeScope(scope, maps)}) is off, so this shows {WHOLE[place.kind]}.{' '}
            <button type="button" onClick={onUse} className="text-emerald-300 underline hover:text-emerald-200">
                Use it here
            </button>
        </p>
    );
}

/** A link to something that's gone, or that this operator can't see. */
export function PlaceMissing({ page, place, children }: { page: PlacePage; place: ViewedPlace; children?: ReactNode }) {
    return (
        <div className="grid place-items-center py-24 text-center">
            <p className="text-sm text-white/70">{sentence(`this ${place.kind} doesn't exist, or it isn't one you can see.`)}</p>
            <button type="button" onClick={() => goTo(page, null)} className="mt-3 text-sm text-emerald-300 hover:underline">
                View everything
            </button>
            {children}
        </div>
    );
}
