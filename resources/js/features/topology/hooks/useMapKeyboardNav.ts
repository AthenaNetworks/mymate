import type { RefObject } from 'react';
import { useReactFlow } from '@xyflow/react';
import { isUncovered } from '../lib/keyboard';
import { useMapKeys } from '../lib/shortcuts';

/** How far one arrow press pans the map, in screen pixels (Leaflet's default on /geo is 80). */
const PAN_STEP = 80;

/** Which way the view moves for an arrow key: the map content shifts opposite to where you look. */
export function panDelta(key: string, step = PAN_STEP): { dx: number; dy: number } | null {
    switch (key) {
        case 'ArrowLeft':
            return { dx: step, dy: 0 };
        case 'ArrowRight':
            return { dx: -step, dy: 0 };
        case 'ArrowUp':
            return { dx: 0, dy: step };
        case 'ArrowDown':
            return { dx: 0, dy: -step };
        default:
            return null;
    }
}

/** The zoom / fit keys, shared with /geo (GeoZoomControls). */
export const ZOOM_IN_KEYS = ['+', '='];
export const ZOOM_OUT_KEYS = ['-', '_'];
export const FIT_KEY = '0';

/**
 * Keyboard navigation for the map canvas, the same keys as /geo's (GeoZoomControls):
 * `+` / `=` zoom in, `-` / `_` zoom out, `0` fits the map to the view, and the arrow keys pan
 * while nothing is selected (with cards or links selected, arrows are left to React Flow,
 * which moves selected cards). Registered with the map's shortcut listener (lib/shortcuts), so
 * the shared rules apply: focus on the map, its toolbar or nothing, never while typing, never
 * with Ctrl / Cmd / Alt (browser zoom keeps working). `fit` is whatever the Fit to view button does; `controls` is the zoom pill, and the
 * keys do nothing while it's covered (a dialog is open).
 */
export function useMapKeyboardNav(fit: () => void, controls: RefObject<HTMLElement | null>) {
    const { zoomIn, zoomOut, getViewport, setViewport, getNodes, getEdges } = useReactFlow();

    useMapKeys((e) => {
        if (![...ZOOM_IN_KEYS, ...ZOOM_OUT_KEYS, FIT_KEY].includes(e.key) && panDelta(e.key) === null) return false;
        if (!isUncovered(controls.current)) return false;

        if (ZOOM_IN_KEYS.includes(e.key)) {
            zoomIn({ duration: 200 });
        } else if (ZOOM_OUT_KEYS.includes(e.key)) {
            zoomOut({ duration: 200 });
        } else if (e.key === FIT_KEY) {
            fit();
        } else {
            const d = panDelta(e.key)!;
            if (getNodes().some((n) => n.selected) || getEdges().some((ed) => ed.selected)) return false;
            const v = getViewport();
            // Instant while the key auto-repeats, so a held arrow scrolls smoothly instead of queueing animations.
            void setViewport({ x: v.x + d.dx, y: v.y + d.dy, zoom: v.zoom }, { duration: e.repeat ? 0 : 120 });
        }
        return true;
    });
}
