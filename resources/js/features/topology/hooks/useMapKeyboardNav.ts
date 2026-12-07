import { useEffect, useRef, type RefObject } from 'react';
import { useReactFlow, useStoreApi } from '@xyflow/react';
import { isMapShortcut, isUncovered } from '../lib/keyboard';

/** How far one arrow press pans the map, in screen pixels (Leaflet's default on /geo is 80). */
const PAN_STEP = 80;

/** Which way the view moves for an arrow key: the map content shifts opposite to where you look. */
function panDelta(key: string, step = PAN_STEP): { dx: number; dy: number } | null {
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

/**
 * Keyboard navigation for the map canvas, like Leaflet's on /geo:
 * `+` / `=` zoom in, `-` / `_` zoom out, `0` fits the map to the view, and the arrow keys pan
 * while nothing is selected (with cards or links selected, arrows are left to React Flow,
 * which moves selected cards). The shared rules in lib/keyboard apply: focus on the map, its
 * toolbar or nothing, never while typing, never with Ctrl / Cmd / Alt (browser zoom keeps
 * working). `fit` is whatever the Fit to view button does; `controls` is the zoom pill, and the
 * keys do nothing while it's covered (a dialog is open).
 */
export function useMapKeyboardNav(fit: () => void, controls: RefObject<HTMLElement | null>) {
    const { zoomIn, zoomOut, getViewport, setViewport, getNodes, getEdges } = useReactFlow();
    const store = useStoreApi();

    // Read through a ref so the listener is attached once, not per render.
    const onKey = useRef<(e: KeyboardEvent) => void>(() => {});
    onKey.current = (e: KeyboardEvent) => {
        if (!isMapShortcut(e, store.getState().domNode)) return;
        if (!['+', '=', '-', '_', '0'].includes(e.key) && panDelta(e.key) === null) return;
        if (!isUncovered(controls.current)) return;

        if (e.key === '+' || e.key === '=') {
            e.preventDefault();
            zoomIn({ duration: 200 });
        } else if (e.key === '-' || e.key === '_') {
            e.preventDefault();
            zoomOut({ duration: 200 });
        } else if (e.key === '0') {
            e.preventDefault();
            fit();
        } else {
            const d = panDelta(e.key);
            if (!d) return;
            if (getNodes().some((n) => n.selected) || getEdges().some((ed) => ed.selected)) return;
            e.preventDefault();
            const v = getViewport();
            // Instant while the key auto-repeats, so a held arrow scrolls smoothly instead of queueing animations.
            setViewport({ x: v.x + d.dx, y: v.y + d.dy, zoom: v.zoom }, { duration: e.repeat ? 0 : 120 });
        }
    };

    useEffect(() => {
        const handler = (e: KeyboardEvent) => onKey.current(e);
        window.addEventListener('keydown', handler);
        return () => window.removeEventListener('keydown', handler);
    }, []);
}
