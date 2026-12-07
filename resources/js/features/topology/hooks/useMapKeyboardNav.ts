import { useEffect, useRef } from 'react';
import { useReactFlow, useStoreApi } from '@xyflow/react';

/** How far one arrow press pans the map, in screen pixels (Leaflet's default on /geo is 80). */
const PAN_STEP = 80;

function isTyping(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) return false;
    return target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName);
}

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
 * which moves selected cards). Only acts while focus is on the canvas or on nothing, never
 * while typing, and never with Ctrl / Cmd / Alt held, so browser zoom keeps working.
 * `fit` is whatever the Fit to view button does.
 */
export function useMapKeyboardNav(fit: () => void) {
    const { zoomIn, zoomOut, getViewport, setViewport, getNodes, getEdges } = useReactFlow();
    const store = useStoreApi();

    // Read through a ref so the listener is attached once, not per render.
    const onKey = useRef<(e: KeyboardEvent) => void>(() => {});
    onKey.current = (e: KeyboardEvent) => {
        if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey) return;
        if (isTyping(e.target)) return;
        const root = store.getState().domNode;
        if (!(e.target === document.body || (e.target instanceof globalThis.Node && root?.contains(e.target)))) return;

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
