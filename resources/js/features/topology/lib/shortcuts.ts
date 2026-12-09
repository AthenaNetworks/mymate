import { useEffect, useRef } from 'react';
import { IS_MAC, isMapShortcut, modShortcut } from './keyboard';

/**
 * The map view's single-key shortcuts: one `keydown` listener for all of them, and one table that
 * says what each key does, read by the `?` overlay (ShortcutHelp) and by the key hints in menus.
 *
 * A component registers a handler with `useMapKeys`. The listener applies the shared rules first
 * (lib/keyboard `isMapShortcut`: no Ctrl / Cmd / Alt, not while typing, focus on the map or
 * nothing), then offers the key to each handler, newest first, until one returns true; that one
 * consumes it (`preventDefault`). Each handler checks for itself that its own control isn't under
 * a dialog (`isUncovered`).
 *
 * The note clipboard's Ctrl / Cmd + C, V, D (useNoteClipboard) keep their own listener, since they
 * are modifier shortcuts; they're listed in the table so the overlay shows them.
 */

export type MapKeyHandler = (e: KeyboardEvent) => boolean;

const handlers: { current: MapKeyHandler }[] = [];

function dispatch(e: KeyboardEvent) {
    if (!isMapShortcut(e)) return;
    for (let i = handlers.length - 1; i >= 0; i--) {
        if (handlers[i].current(e)) {
            e.preventDefault();
            return;
        }
    }
}

/** Register a handler for the map's single-key shortcuts while the component is mounted. */
export function useMapKeys(handler: MapKeyHandler) {
    const ref = useRef(handler);
    ref.current = handler;
    useEffect(() => {
        if (handlers.length === 0) window.addEventListener('keydown', dispatch);
        handlers.push(ref);
        return () => {
            const i = handlers.indexOf(ref);
            if (i >= 0) handlers.splice(i, 1);
            if (handlers.length === 0) window.removeEventListener('keydown', dispatch);
        };
    }, []);
}

export type KeyId =
    | 'zoomIn'
    | 'zoomOut'
    | 'fit'
    | 'pan'
    | 'search'
    | 'maps'
    | 'open'
    | 'openTab'
    | 'edit'
    | 'remove'
    | 'delete'
    | 'deselect'
    | 'panel'
    | 'copy'
    | 'paste'
    | 'duplicate'
    | 'help';

type KeyDef = {
    keys: string[]; // as shown, one chip each
    label: string;
    diagramOnly?: boolean; // not in geographic mode
};

const BACKSPACE = IS_MAC ? '⌫' : 'Backspace';
const DELETE = IS_MAC ? 'Fn+⌫' : 'Del';

export const KEYS: Record<KeyId, KeyDef> = {
    zoomIn: { keys: ['+'], label: 'Zoom in', diagramOnly: true },
    zoomOut: { keys: ['-'], label: 'Zoom out', diagramOnly: true },
    fit: { keys: ['0'], label: 'Fit the map to the window', diagramOnly: true },
    pan: { keys: ['←', '↑', '→', '↓'], label: 'Pan (while nothing is selected)', diagramOnly: true },
    search: { keys: ['/'], label: 'Find a device', diagramOnly: true },
    maps: { keys: ['M'], label: 'Switch map' },
    open: { keys: ['O'], label: 'Open the selected device, map or link' },
    openTab: { keys: ['Shift+O'], label: 'Open it in a new tab' },
    edit: { keys: ['E'], label: 'Edit the selection' },
    remove: { keys: [BACKSPACE], label: 'Remove selected devices from this map (notes and links are deleted)' },
    delete: { keys: [DELETE], label: 'Delete the selection (devices everywhere)' },
    deselect: { keys: ['Esc'], label: 'Close the open dialog or menu, else clear the selection' },
    panel: { keys: ['I'], label: 'Show or hide the side panel (device or map tools)' },
    copy: { keys: [modShortcut('C')], label: 'Copy selected notes', diagramOnly: true },
    paste: { keys: [modShortcut('V')], label: 'Paste notes', diagramOnly: true },
    duplicate: { keys: [modShortcut('D')], label: 'Duplicate selected notes', diagramOnly: true },
    help: { keys: ['?'], label: 'Show these shortcuts' },
};

export const KEY_GROUPS: { title: string; ids: KeyId[] }[] = [
    { title: 'Move around', ids: ['zoomIn', 'zoomOut', 'fit', 'pan'] },
    { title: 'Find', ids: ['search', 'maps'] },
    { title: 'Selection', ids: ['open', 'openTab', 'edit', 'remove', 'delete', 'deselect'] },
    { title: 'View', ids: ['panel'] },
    { title: 'Notes', ids: ['copy', 'paste', 'duplicate'] },
    { title: 'Help', ids: ['help'] },
];

/** The key to show beside a menu item, e.g. "O" or "Del". */
export const keyHint = (id: KeyId): string => KEYS[id].keys.join(' ');
