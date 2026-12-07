/**
 * Shared rules for the map view's single-key shortcuts (+ - 0 arrows, / and m).
 *
 * A shortcut acts only when:
 * - no Ctrl / Cmd / Alt is held (Shift is allowed: `+` and, on some layouts, `/` need it);
 * - nobody is typing (inputs, textareas, selects, contenteditable such as a note being edited);
 * - focus is on nothing (`body`) or inside the map view: an element marked `data-map-keys`
 *   (the toolbar, the canvas) or one passed in `within`;
 * - and, via `isUncovered`, the control the shortcut stands for is actually on screen and not
 *   under a dialog or menu - many of the map's dialogs aren't portaled and leave focus on `body`.
 */

export function isTyping(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) return false;
    return target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName);
}

export function isMapShortcut(e: KeyboardEvent, within?: Element | null): boolean {
    if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey) return false;
    const t = e.target;
    if (isTyping(t)) return false;
    if (t === document.body) return true;
    if (!(t instanceof Element)) return false;
    return t.closest('[data-map-keys]') !== null || (within != null && within.contains(t));
}

/** Whether `el` is laid out and is the top thing at its own centre (not hidden, not covered). */
export function isUncovered(el: Element | null | undefined): boolean {
    if (!el) return false;
    const r = el.getBoundingClientRect();
    if (r.width === 0 || r.height === 0) return false; // display: none (eg the other breakpoint's control)
    const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
    return hit !== null && (hit === el || el.contains(hit));
}

const PLATFORM =
    typeof navigator === 'undefined' ? '' : ((navigator as Navigator & { userAgentData?: { platform?: string } }).userAgentData?.platform ?? navigator.userAgent);
export const IS_MAC = /mac|iphone|ipad/i.test(PLATFORM);

/** A Ctrl/Cmd shortcut label for a menu, e.g. "⌘C" on a Mac, "Ctrl+C" elsewhere. */
export const modShortcut = (key: string) => (IS_MAC ? `⌘${key}` : `Ctrl+${key}`);
