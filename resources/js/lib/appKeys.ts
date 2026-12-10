import { useEffect, useRef } from 'react';

/**
 * App-wide single-key shortcuts: keys that work on every page, not just the map (G for the menu,
 * ? for the shortcut list off the map pages).
 *
 * A key acts only when no Ctrl / Cmd / Alt is held (Shift is allowed: `?` needs it) and nobody is
 * typing. Unlike the map's keys (topology/lib/shortcuts), focus can be anywhere; each handler
 * checks for itself, with `isUncovered`, that its control isn't under a dialog.
 */

export function isTyping(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) return false;
    return target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName);
}

/** Whether `el` is laid out and is the top thing at its own centre (not hidden, not covered). */
export function isUncovered(el: Element | null | undefined): boolean {
    if (!el) return false;
    const r = el.getBoundingClientRect();
    if (r.width === 0 || r.height === 0) return false; // display: none (eg the other breakpoint's control)
    const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
    return hit !== null && (hit === el || el.contains(hit));
}

export function isAppShortcut(e: KeyboardEvent): boolean {
    return !(e.defaultPrevented || e.isComposing || e.ctrlKey || e.metaKey || e.altKey) && !isTyping(e.target);
}

/** Listen for an app-wide key while mounted. Return true from `handler` to consume the key. */
export function useAppKey(handler: (e: KeyboardEvent) => boolean) {
    const ref = useRef(handler);
    ref.current = handler;
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (isAppShortcut(e) && ref.current(e)) e.preventDefault();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);
}
