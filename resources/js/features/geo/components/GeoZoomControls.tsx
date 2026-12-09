import { useRef } from 'react';
import type L from 'leaflet';
import { CornersOut, Minus, Plus } from '@phosphor-icons/react';
import { FIT_KEY, ZOOM_IN_KEYS, ZOOM_OUT_KEYS, panDelta } from '../../topology/hooks/useMapKeyboardNav';
import { isUncovered } from '../../topology/lib/keyboard';
import { keyHint, useMapKeys } from '../../topology/lib/shortcuts';

/**
 * The Geo page's zoom / fit pill, matching the Map page's (MapControls) in place of Leaflet's stock
 * +/- buttons. Fit to view goes back to the opening view (every placed device in sight); its icon
 * turns green once the map has moved away from that, as a hint there's something to return to.
 * The buttons are full touch size on a phone and compact from the `sm` breakpoint up.
 *
 * Its keys are the Map page's: `+` / `-` zoom one level, `0` fits, and the arrows pan 80 px
 * (always: nothing on this page moves with the arrows). Leaflet's own keyboard handler is off
 * (GeoView), since it only listened once the map had been clicked, and Shift tripled its steps.
 * The keys go through the map shortcut listener, so they wait while typing or with a dialog open
 * (this pill covered).
 */
export function GeoZoomControls({ map, fitted, onFit }: { map: L.Map | null; fitted: boolean; onFit: () => void }) {
    const pill = useRef<HTMLDivElement>(null);

    useMapKeys((e) => {
        const d = panDelta(e.key);
        if (!map || (![...ZOOM_IN_KEYS, ...ZOOM_OUT_KEYS, FIT_KEY].includes(e.key) && d === null)) return false;
        if (!isUncovered(pill.current)) return false;
        if (ZOOM_IN_KEYS.includes(e.key)) map.zoomIn();
        else if (ZOOM_OUT_KEYS.includes(e.key)) map.zoomOut();
        else if (e.key === FIT_KEY) onFit();
        // panDelta says how the content moves; Leaflet's panBy takes how the view moves, the other way.
        // Instant while the key auto-repeats, so a held arrow scrolls smoothly.
        else if (d) map.panBy([-d.dx, -d.dy], { animate: !e.repeat });
        return true;
    });

    if (!map) return null;
    const btn = 'grid h-11 w-11 place-items-center text-white/55 transition-colors duration-200 ease-fluid hover:bg-white/5 hover:text-white active:scale-95 sm:h-8 sm:w-8';

    return (
        <div ref={pill} className="mm-zoom absolute left-3 top-3 z-10 flex flex-col overflow-hidden rounded-full bg-surface/80 shadow-[0_8px_24px_-8px_rgba(0,0,0,0.7)] ring-1 ring-white/10 backdrop-blur-xl">
            <button onClick={() => map.zoomIn()} title={`Zoom in (${keyHint('zoomIn')})`} aria-label="Zoom in" className={btn}>
                <Plus weight="bold" className="h-4 w-4" />
            </button>
            <div className="mm-zoom-div mx-2 h-px bg-white/10" />
            <button onClick={() => map.zoomOut()} title={`Zoom out (${keyHint('zoomOut')})`} aria-label="Zoom out" className={btn}>
                <Minus weight="bold" className="h-4 w-4" />
            </button>
            <div className="mm-zoom-div mx-2 h-px bg-white/10" />
            <button onClick={onFit} title={`Fit to view (${keyHint('fit')})`} aria-label="Fit to view" className={`${btn} ${fitted ? '' : '!text-emerald-300'}`}>
                <CornersOut weight="bold" className="h-4 w-4" />
            </button>
        </div>
    );
}
