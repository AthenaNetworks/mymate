import { useContext, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { ArrowUp } from '@phosphor-icons/react';
import { setActiveMap } from '../../../lib/shellStore';
import { OffMapParents } from '../lib/parentLines';

/**
 * The up-arrow above a card whose parent isn't on this map, so there's nothing to draw a line to.
 * Hovering (or focusing) it names the parent and its map; clicking goes to that map. The tooltip is
 * portalled to <body>, or neighbouring cards would paint over it.
 */
export function OffMapParentChip({ deviceId }: { deviceId: number }) {
    const parent = useContext(OffMapParents)?.get(deviceId);
    const ref = useRef<HTMLButtonElement>(null);
    const [at, setAt] = useState<{ x: number; y: number } | null>(null);
    if (!parent) return null;

    const name = parent.name ?? 'a device you can\'t see';
    const where = parent.mapId !== null ? `On ${parent.mapName ?? 'another map'}` : 'Not on this map';
    const show = () => {
        const box = ref.current?.getBoundingClientRect();
        if (box) setAt({ x: box.right + 8, y: box.top + box.height / 2 });
    };
    const hide = () => setAt(null);

    return (
        <>
            <button
                ref={ref}
                type="button"
                aria-label={`Parent: ${name}. ${where}.${parent.mapId !== null ? ' Go to that map' : ''}`}
                onMouseEnter={show}
                onMouseLeave={hide}
                onFocus={show}
                onBlur={hide}
                onClick={(e) => {
                    e.stopPropagation();
                    hide();
                    if (parent.mapId !== null) setActiveMap(parent.mapId);
                }}
                style={{ color: 'var(--map-parent)', borderColor: 'var(--map-parent)' }}
                className={`nodrag nopan absolute -top-8 left-1/2 grid h-6 w-6 -translate-x-1/2 place-items-center rounded-full border bg-surface ${parent.mapId !== null ? 'cursor-pointer' : 'cursor-default'}`}
            >
                <ArrowUp weight="bold" className="h-3 w-3" />
            </button>
            {at && createPortal(
                <div
                    role="tooltip"
                    style={{ left: at.x, top: at.y }}
                    className="pointer-events-none fixed z-50 -translate-y-1/2 rounded-xl bg-surface px-3 py-2 text-xs text-white/60 shadow-[0_10px_28px_-6px_rgba(0,0,0,0.7)] ring-1 ring-white/10"
                >
                    <p className="font-semibold text-white">Parent: {name}</p>
                    <p>{where}</p>
                </div>,
                document.body,
            )}
        </>
    );
}
