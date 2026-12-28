import type { SmokeMenuData } from '../api/smokeshow';
import { showQuery, type Smokeshow } from './smokeshowStore';

// What the menu opens besides custom smokeshows. In the URL as ?view=site:12, with &below=34 for
// only that device and what's behind it.

/** `worst` is every device, as links from before there were several lists mean it. */
export type WorstView = 'worst-infrastructure' | 'worst-routers' | 'worst-access' | 'worst-other' | 'worst';
export type QuickView = WorstView | 'internet' | 'routers';
export type Place = { kind: 'site' | 'map' | 'device'; id: number } | { kind: 'quick'; id: QuickView };

/** The "Worst right now" lists. Each ranks its own devices, so a noisy printer doesn't push a switch off the list. */
export const WORST: { id: WorstView; label: string; of: string }[] = [
    { id: 'worst-infrastructure', label: 'Infrastructure', of: 'Internet connections, routers, switches and access points' },
    { id: 'worst-routers', label: 'Internet and routers', of: 'Internet connections and routers' },
    { id: 'worst-access', label: 'Switches and access points', of: 'Switches and access points' },
    { id: 'worst-other', label: 'Everything else', of: 'Servers and devices of an unknown type' },
    { id: 'worst', label: 'All devices', of: 'Every kind of device' },
];
export const worstOf = (p: Place | null) => (p?.kind === 'quick' ? WORST.find((w) => w.id === p.id) : undefined);

const WORST_KEY = 'mymate.smokeshow.worst.v1';

/** The "Worst right now" list last opened in this browser: what Smokeshow starts on. */
export function lastWorst(): WorstView {
    try {
        const id = window.localStorage.getItem(WORST_KEY);
        return WORST.find((w) => w.id === id)?.id ?? WORST[0].id;
    } catch {
        return WORST[0].id;
    }
}

export function keepWorst(id: WorstView) {
    try {
        window.localStorage.setItem(WORST_KEY, id);
    } catch {
        // blocked storage: it starts on the first one again
    }
}

/** The quick views, as they're named on their own. */
export const QUICK: { id: QuickView; label: string }[] = [
    ...WORST.map((w) => ({ id: w.id, label: `Worst right now: ${w.label}` })),
    { id: 'internet', label: 'Internet connections' },
    { id: 'routers', label: 'All routers' },
];

export const placeKey = (p: Place) => `${p.kind}:${p.id}`;

export function readPlace(raw: string | null): Place | null {
    const [kind, id] = (raw ?? '').split(':');
    if (kind === 'quick') return QUICK.some((q) => q.id === id) ? { kind, id: id as QuickView } : null;
    if ((kind === 'site' || kind === 'map' || kind === 'device') && /^[1-9]\d{0,14}$/.test(id ?? '')) return { kind, id: Number(id) };
    return null;
}

/** The query for a place, without what an earlier one or a custom smokeshow left there. */
export const placeQuery = (p: Place, below: number | null = null): Record<string, string | null> => ({
    view: placeKey(p),
    below: below === null ? null : String(below),
    show: null,
    name: null,
    scope: null,
});

/** The query for a custom smokeshow, without what a place left there. */
export const customQuery = (s: Smokeshow): Record<string, string | null> => ({ ...showQuery(s), view: null, below: null });

/** Its name from the menu, before its devices are loaded. */
export function placeName(p: Place, menu: SmokeMenuData | undefined): string | null {
    if (p.kind === 'quick') return QUICK.find((q) => q.id === p.id)?.label ?? null;
    const rows = p.kind === 'map' ? menu?.maps : p.kind === 'site' ? menu?.kinds.flatMap((k) => k.sites) : [];
    return rows?.find((r) => r.id === p.id)?.name ?? null;
}
