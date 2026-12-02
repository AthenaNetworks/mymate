import { useSyncExternalStore } from 'react';

/**
 * Whether the map page draws inter-map portals (the cards for links that lead to a device on
 * another map) and their dashed lines.
 *
 * The starting state and whether users may change it come from the server's environment
 * (MYMATE_MAP_PORTALS_DEFAULT / MYMATE_MAP_PORTALS_TOGGLE), handed over as meta tags by the blade
 * shell - only emitted when they differ from the defaults (shown, toggle offered). The toolbar
 * toggle lasts for this page load only (it carries across map switches, not reloads), so the
 * environment stays the one lasting setting until there's a Settings page entry for it.
 */

function meta(name: string): string | null {
    if (typeof document === 'undefined') return null;
    return document.querySelector(`meta[name="${name}"]`)?.getAttribute('content') ?? null;
}

/** Portals are shown when a map opens (MYMATE_MAP_PORTALS_DEFAULT isn't hidden/false). */
export const PORTALS_SHOWN_BY_DEFAULT = meta('mymate:map-portals') !== 'hidden';

/** Users get the show/hide toggle (MYMATE_MAP_PORTALS_TOGGLE isn't turned off). */
export const PORTALS_TOGGLE_ALLOWED = meta('mymate:map-portals-toggle') !== '0';

let shown = PORTALS_SHOWN_BY_DEFAULT;
const listeners = new Set<() => void>();

function subscribe(fn: () => void): () => void {
    listeners.add(fn);
    return () => listeners.delete(fn);
}

/** Show or hide portals. A no-op when the administrator has turned the toggle off. */
export function setPortalsShown(next: boolean): void {
    if (!PORTALS_TOGGLE_ALLOWED || next === shown) return;
    shown = next;
    listeners.forEach((fn) => fn());
}

export function usePortalsShown(): boolean {
    return useSyncExternalStore(subscribe, () => shown);
}
