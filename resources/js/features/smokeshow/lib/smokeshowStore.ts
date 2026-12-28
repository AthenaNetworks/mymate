import { SCOPE_DEVICE_TYPES, isFleetWide, type FullScope } from '../../../lib/scope';
import type { DeviceType } from '../../../types';

// The saved smokeshows and how the page is set out, kept in this browser. Read defensively:
// storage can be blocked, hand-edited or written by another version, and a link's filter comes
// from someone else, so both go through the same checks.

export interface Smokeshow {
    id: string;
    name: string;
    scope: FullScope;
}

/** `now` is the order "Worst right now" comes in. */
export type SmokeSort = 'topology' | 'now' | 'worst' | 'latency' | 'jitter' | 'name';
export type SmokeLayout = 'strips' | 'rows' | 'compact';

export const SORTS: { value: SmokeSort; label: string; title: string }[] = [
    { value: 'topology', label: 'Topology', title: 'Each device under the one it connects through' },
    { value: 'worst', label: 'Worst first', title: 'Most packet loss over the range, then highest latency' },
    { value: 'latency', label: 'Highest latency', title: 'Highest average latency over the range' },
    { value: 'jitter', label: 'Most jitter', title: 'Highest average jitter over the range' },
    { value: 'name', label: 'Name', title: 'By name, A to Z' },
];
export const RANGES: { key: string; seconds: number }[] = [
    { key: '6h', seconds: 21_600 },
    { key: '24h', seconds: 86_400 },
    { key: '7d', seconds: 604_800 },
    { key: '30d', seconds: 2_592_000 },
    { key: '90d', seconds: 7_776_000 },
];

export interface SmokePrefs {
    show: SmokeLayout;
    sameScale: boolean;
    lossColumns: boolean; // a faint column behind each step with packet loss
    sort: SmokeSort; // of custom smokeshows and quick views
    placeSort: SmokeSort; // of sites and maps
    range: string;
}

export interface SmokeState {
    shows: Smokeshow[];
    prefs: SmokePrefs;
}

export const STORAGE_KEY = 'mymate.smokeshow.v1';
const DEFAULT_PREFS: SmokePrefs = { show: 'strips', sameScale: false, lossColumns: true, sort: 'worst', placeSort: 'topology', range: '24h' };
const NAME_MAX = 80;
const LIST_MAX = 500;

const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);

/** A filter as the editor writes it, or null when it isn't one or covers every device. */
export function readScope(raw: unknown): FullScope | null {
    if (!isRecord(raw)) return null;
    const ids = (v: unknown) => (Array.isArray(v) ? [...new Set(v.filter((n): n is number => Number.isSafeInteger(n) && n > 0))].slice(0, LIST_MAX) : []);
    const side = (v: unknown) => {
        const r = isRecord(v) ? v : {};
        const types = Array.isArray(r.device_types) ? r.device_types : [];
        return {
            device_types: SCOPE_DEVICE_TYPES.map((t) => t.value).filter((t: DeviceType) => types.includes(t)),
            map_ids: ids(r.map_ids),
            submaps: r.submaps === true,
            device_ids: ids(r.device_ids),
        };
    };
    const scope: FullScope = { type: 'combination', include: side(raw.include), exclude: side(raw.exclude) };
    return isFleetWide(scope) ? null : scope;
}

const readSort = (v: unknown, fallback: SmokeSort): SmokeSort => SORTS.find((s) => s.value === v)?.value ?? fallback;

export function cleanName(raw: unknown): string {
    return typeof raw === 'string' ? raw.trim().slice(0, NAME_MAX) : '';
}

export const sameScope = (a: FullScope, b: FullScope) => JSON.stringify(readScope(a)) === JSON.stringify(readScope(b));

/** Not crypto.randomUUID: that's missing when the app is opened over plain HTTP. */
export function newId(): string {
    return Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
}

export function readState(): SmokeState {
    let raw: unknown = null;
    try {
        raw = JSON.parse(window.localStorage.getItem(STORAGE_KEY) ?? 'null');
    } catch {
        // blocked or damaged storage: start empty
    }
    const r = isRecord(raw) ? raw : {};
    const p = isRecord(r.prefs) ? r.prefs : {};
    const shows: Smokeshow[] = [];
    for (const s of Array.isArray(r.shows) ? r.shows : []) {
        if (!isRecord(s) || typeof s.id !== 'string' || s.id === '' || shows.some((o) => o.id === s.id)) continue;
        const scope = readScope(s.scope);
        if (scope) shows.push({ id: s.id, name: cleanName(s.name) || 'Smokeshow', scope });
    }
    return {
        shows,
        prefs: {
            show: p.show === 'rows' || p.show === 'compact' ? p.show : DEFAULT_PREFS.show,
            sameScale: p.sameScale === true,
            lossColumns: p.lossColumns !== false, // on unless turned off, so older saved prefs keep them
            sort: readSort(p.sort, DEFAULT_PREFS.sort),
            placeSort: readSort(p.placeSort, DEFAULT_PREFS.placeSort),
            range: RANGES.some((x) => x.key === p.range) ? (p.range as string) : DEFAULT_PREFS.range,
        },
    };
}

/** False when the browser wouldn't keep it. */
export function writeState(s: SmokeState): boolean {
    try {
        window.localStorage.setItem(STORAGE_KEY, JSON.stringify(s));
        return true;
    } catch {
        return false;
    }
}

/**
 * Which smokeshow the URL asks for. A link carries the filter and name as well as the id, so it
 * opens in a browser that hasn't saved it (`saved: false`). An id saved here whose filter differs
 * from the link's shows the link's. With nothing in the URL, the first saved one.
 */
export function showFromUrl(params: URLSearchParams, shows: Smokeshow[]): { show: Smokeshow; saved: boolean } | null {
    const id = params.get('show');
    const byId = shows.find((s) => s.id === id);
    let scope: FullScope | null = null;
    try {
        scope = readScope(JSON.parse(params.get('scope') ?? 'null'));
    } catch {
        // not JSON: as if the link had no filter
    }
    if (scope) {
        const linked = scope;
        const name = cleanName(params.get('name')) || 'Shared smokeshow';
        const match = byId && sameScope(byId.scope, linked) ? byId : shows.find((s) => s.name === name && sameScope(s.scope, linked));
        return match ? { show: match, saved: true } : { show: { id: 'link', name, scope: linked }, saved: false };
    }
    const show = byId ?? shows[0];
    return show ? { show, saved: true } : null;
}

export function showQuery(s: Smokeshow): Record<string, string> {
    return { show: s.id, name: s.name, scope: JSON.stringify(s.scope) };
}
