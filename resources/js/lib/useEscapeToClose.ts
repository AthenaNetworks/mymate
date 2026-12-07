import { useEffect, useRef } from 'react';

/**
 * Esc closes the topmost open dialog, menu or drop-down, and only that one.
 *
 * Every overlay that should close on Esc registers here while it's open; they form a stack in the
 * order they opened. One `keydown` listener, in the capture phase, hands Esc to the newest and
 * stops it there. So a drop-down inside a dialog closes on the first Esc and the dialog on the
 * next, and the key never reaches what's underneath (the map clearing its selection, the
 * wallboard leaving full screen).
 *
 * Nothing registered: Esc goes on as normal, to search boxes (useListKeys), note editing and the
 * map's own shortcuts.
 *
 * Pass `active` for an overlay that stays mounted while closed, such as a drop-down's `open`.
 * Overlays that open together in one render register child first: open nested ones afterwards.
 */
const stack: { current: () => void }[] = [];

function onKeyDown(e: KeyboardEvent) {
    if (e.key !== 'Escape' || e.isComposing || e.defaultPrevented) return;
    const top = stack[stack.length - 1];
    if (!top) return;
    e.preventDefault();
    e.stopPropagation();
    top.current();
}

export function useEscapeToClose(onClose: () => void, active = true) {
    const ref = useRef(onClose);
    ref.current = onClose;
    useEffect(() => {
        if (!active) return;
        if (stack.length === 0) window.addEventListener('keydown', onKeyDown, true);
        stack.push(ref);
        return () => {
            const i = stack.indexOf(ref);
            if (i >= 0) stack.splice(i, 1);
            if (stack.length === 0) window.removeEventListener('keydown', onKeyDown, true);
        };
    }, [active]);
}
