import { useRef } from 'react';
import { Panel, useReactFlow, useStore } from '@xyflow/react';
import { Plus, Minus, CornersOut } from '@phosphor-icons/react';
import { useContrast } from '../../../lib/theme';
import { useMapKeyboardNav } from '../hooks/useMapKeyboardNav';

/**
 * Bespoke zoom/fit cluster - a rounded glass pill matching the map toolbar, in place of the
 * stock React Flow <Controls> (whose default buttons are an instant "this is a React Flow app"
 * tell). Uses the flow instance for zoom + fit.
 */
export function MapControls() {
    const { zoomIn, zoomOut, fitView } = useReactFlow();
    const high = useContrast() === 'high';
    const fitPad = high ? 0.08 : 0.3;
    const zoomPct = useStore((st) => Math.round(st.transform[2] * 100));
    const pillRef = useRef<HTMLDivElement>(null);
    useMapKeyboardNav(() => fitView({ duration: 400, padding: fitPad }), pillRef); // + / - / 0 / arrows, the keyboard twin of these buttons
    const btn = 'grid h-8 w-8 place-items-center text-white/55 transition-colors duration-200 ease-fluid hover:bg-white/5 hover:text-white active:scale-95';

    return (
        <Panel position={high ? 'top-left' : 'bottom-left'} className="!m-4">
            <div ref={pillRef} className="mm-zoom flex flex-col overflow-hidden rounded-full bg-surface/80 shadow-[0_8px_24px_-8px_rgba(0,0,0,0.7)] ring-1 ring-white/10 backdrop-blur-xl">
                <button onClick={() => zoomIn({ duration: 200 })} title="Zoom in (+)" className={btn}>
                    <Plus weight="bold" className="h-4 w-4" />
                </button>
                <div className="mm-zoom-div mx-2 h-px bg-white/10" />
                <div className="mm-zoom-pct hidden text-center font-mono text-[11px] font-bold tabular-nums">{zoomPct}%</div>
                <button onClick={() => zoomOut({ duration: 200 })} title="Zoom out (-)" className={btn}>
                    <Minus weight="bold" className="h-4 w-4" />
                </button>
                <div className="mm-zoom-div mx-2 h-px bg-white/10" />
                <button onClick={() => fitView({ duration: 400, padding: fitPad })} title="Fit to view (0)" className={btn}>
                    <CornersOut weight="bold" className="h-4 w-4" />
                </button>
            </div>
        </Panel>
    );
}
