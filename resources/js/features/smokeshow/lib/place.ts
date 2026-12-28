import type { SmokeMenuData } from '../api/smokeshow';
import { showQuery, type Smokeshow } from './smokeshowStore';

// What the menu opens besides custom smokeshows. In the URL as ?view=site:12, with &below=34 for
// only that device and what's behind it.

export type QuickView = 'worst' | 'internet' | 'routers';
export type Place = { kind: 'site' | 'map' | 'device'; id: number } | { kind: 'quick'; id: QuickView };

export const QUICK: { id: QuickView; label: string }[] = [
    { id: 'worst', label: 'Worst right now' },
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
