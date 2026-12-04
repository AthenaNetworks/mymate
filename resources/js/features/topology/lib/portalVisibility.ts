import { setMapPortals, useMapPortals } from '../../../lib/shellStore';

/**
 * Whether the map page draws inter-map portals (the cards for links that lead to a device on
 * another map) and their dashed lines.
 *
 * The starting state and whether users may change it come from the server's environment
 * (MYMATE_MAP_PORTALS_DEFAULT / MYMATE_MAP_PORTALS_TOGGLE), handed over as meta tags by the blade
 * shell - only emitted when they differ from the defaults (shown, toggle offered).
 *
 * A user's toolbar choice is remembered per browser (shellStore's `mapPortals`, like the dot
 * grid). Until they first click, the server default applies, so a later change to it still
 * reaches them. With the toggle turned off the stored choice is ignored, not deleted: everyone
 * gets the default, and each browser's choice comes back if the toggle is turned on again.
 */

function meta(name: string): string | null {
    if (typeof document === 'undefined') return null;
    return document.querySelector(`meta[name="${name}"]`)?.getAttribute('content') ?? null;
}

/** Portals are shown when a map opens (MYMATE_MAP_PORTALS_DEFAULT isn't hidden/false). */
export const PORTALS_SHOWN_BY_DEFAULT = meta('mymate:map-portals') !== 'hidden';

/** Users get the show/hide toggle (MYMATE_MAP_PORTALS_TOGGLE isn't turned off). */
export const PORTALS_TOGGLE_ALLOWED = meta('mymate:map-portals-toggle') !== '0';

/** Show or hide portals, remembering the choice in this browser. A no-op when the toggle is off. */
export function setPortalsShown(next: boolean): void {
    if (!PORTALS_TOGGLE_ALLOWED) return;
    setMapPortals(next ? 'shown' : 'hidden');
}

export function usePortalsShown(): boolean {
    const choice = useMapPortals();
    if (!PORTALS_TOGGLE_ALLOWED || choice === null) return PORTALS_SHOWN_BY_DEFAULT;
    return choice === 'shown';
}
