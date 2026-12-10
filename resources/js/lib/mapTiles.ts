import { useSyncExternalStore } from 'react';
import { useTheme } from './theme';

/**
 * How the map tiles look: light (as drawn), dark (inverted, app.css .mm-tiles-dark) or `auto`,
 * which follows this browser's app theme. Everyone gets the server's default (MYMATE_MAP_TILES,
 * or an admin's choice in Settings > Geo map); a browser may keep its own choice on top, from the
 * map's settings button. Picking what the default already gives clears that, so the browser goes
 * on following the default when it changes.
 */
export type MapTilesMode = 'auto' | 'light' | 'dark';

const KEY = 'mymate:map-tiles';
const MODES: readonly MapTilesMode[] = ['auto', 'light', 'dark'];
const listeners = new Set<() => void>();

export function getMapTilesOverride(): MapTilesMode | null {
    try {
        const v = localStorage.getItem(KEY);
        return MODES.includes(v as MapTilesMode) ? (v as MapTilesMode) : null;
    } catch {
        return null; // private mode / storage blocked
    }
}

export function setMapTilesOverride(mode: MapTilesMode | null): void {
    try {
        if (mode === null) localStorage.removeItem(KEY);
        else localStorage.setItem(KEY, mode);
    } catch {
        // ignore - storage blocked
    }
    listeners.forEach((l) => l());
}

function subscribe(cb: () => void): () => void {
    listeners.add(cb);
    // Another tab changing it.
    const onStorage = (e: StorageEvent) => {
        if (e.key === KEY) cb();
    };
    window.addEventListener('storage', onStorage);
    return () => {
        listeners.delete(cb);
        window.removeEventListener('storage', onStorage);
    };
}

export function useMapTilesOverride(): MapTilesMode | null {
    return useSyncExternalStore(subscribe, getMapTilesOverride, () => null);
}

export function normaliseMapTiles(v: unknown): MapTilesMode {
    return MODES.includes(v as MapTilesMode) ? (v as MapTilesMode) : 'auto';
}

/**
 * The tiles look for this browser over `serverDefault`. `perBrowser: false` ignores this browser's
 * own choice (the public wallboard, which always shows the server's default).
 */
export function useMapTiles(serverDefault: unknown, perBrowser = true) {
    const theme = useTheme();
    const override = useMapTilesOverride();
    const fallback = normaliseMapTiles(serverDefault);
    const own = perBrowser ? override : null;
    const effective = own ?? fallback;
    const dark = effective === 'dark' || (effective === 'auto' && theme === 'dark');
    return {
        /** What the server gives everyone. */
        fallback,
        /** What this browser shows. */
        effective,
        /** Whether this browser has its own choice that differs from the default. */
        overridden: own !== null && own !== fallback,
        dark,
        /** Pick a look for this browser; the default's own value clears the browser's choice. */
        pick: (mode: MapTilesMode) => setMapTilesOverride(mode === fallback ? null : mode),
        reset: () => setMapTilesOverride(null),
    };
}
