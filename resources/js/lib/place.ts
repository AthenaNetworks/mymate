// What the Availability and Outages pages look at, other than everything: one site, map or device,
// in the URL as ?view=site:12 (the form Smokeshow uses), and &only=1 for a device without what's
// below it.

export type PlaceKind = 'site' | 'map' | 'device';
export interface ViewedPlace {
    kind: PlaceKind;
    id: number;
    only: boolean; // a device alone; false for the others
}

export const KIND_LABEL: Record<PlaceKind, string> = { site: 'Site', map: 'Map', device: 'Device' };

export function readViewed(params: URLSearchParams): ViewedPlace | null {
    const m = /^(site|map|device):([1-9]\d{0,14})$/.exec(params.get('view') ?? '');
    if (!m) return null;
    const kind = m[1] as PlaceKind;
    return { kind, id: Number(m[2]), only: kind === 'device' && params.get('only') === '1' };
}

export const viewedKey = (p: ViewedPlace) => `${p.kind}:${p.id}`;

/** The query string's part (and the API's): null where there's nothing to say. */
export const viewedQuery = (p: ViewedPlace | null): { view: string | null; only: string | null } => ({
    view: p ? viewedKey(p) : null,
    only: p?.only ? '1' : null,
});

/** As request parameters, with nothing for everything. */
export const viewedParams = (p: ViewedPlace | null | undefined): { view?: string; only?: 1 } => (p ? { view: viewedKey(p), ...(p.only ? { only: 1 as const } : {}) } : {});

/** "/outages?view=site:12&range=24h". */
export function viewedHref(path: string, p: ViewedPlace, more: Record<string, string | null> = {}): string {
    const q = Object.entries({ ...viewedQuery(p), ...more }).filter((e): e is [string, string] => e[1] !== null);
    // Colons are fine in a query, and easier to read than %3A.
    return `${path}?${q.map(([k, v]) => `${k}=${encodeURIComponent(v).replaceAll('%3A', ':')}`).join('&')}`;
}

// --- The places last looked at in this browser.

export interface RecentPlace {
    kind: PlaceKind;
    id: number;
    name: string;
}

const RECENT_KEY = 'mymate.places.recent.v1';
const RECENT_KEPT = 6;

export function recentPlaces(): RecentPlace[] {
    try {
        const raw: unknown = JSON.parse(window.localStorage.getItem(RECENT_KEY) ?? '[]');
        return (Array.isArray(raw) ? raw : [])
            .filter((r): r is RecentPlace => !!r && typeof r === 'object' && r.kind in KIND_LABEL && Number.isSafeInteger(r.id) && r.id > 0 && typeof r.name === 'string')
            .slice(0, RECENT_KEPT);
    } catch {
        return [];
    }
}

function keepRecent(list: RecentPlace[]): void {
    try {
        window.localStorage.setItem(RECENT_KEY, JSON.stringify(list.slice(0, RECENT_KEPT)));
    } catch {
        // blocked or full storage: there's just no Recent list
    }
}

const isSame = (a: RecentPlace, b: { kind: PlaceKind; id: number }) => a.kind === b.kind && a.id === b.id;

export function rememberPlace(p: RecentPlace): void {
    keepRecent([{ kind: p.kind, id: p.id, name: p.name }, ...recentPlaces().filter((r) => !isSame(r, p))]);
}

/** One that turned out to be gone. */
export function forgetPlace(p: { kind: PlaceKind; id: number }): void {
    keepRecent(recentPlaces().filter((r) => !isSame(r, p)));
}
