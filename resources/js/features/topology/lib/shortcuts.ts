import { useEffect, useRef } from 'react';
import { IS_MAC, isMapShortcut, modShortcut } from './keyboard';

/**
 * The map view's single-key shortcuts (and, in the table, the app-wide G and ?, see lib/appKeys): one `keydown` listener for all of them, and one table that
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
    | 'panGeo'
    | 'search'
    | 'goTo'
    | 'listSearch'
    | 'maps'
    | 'filter'
    | 'settings'
    | 'open'
    | 'openTab'
    | 'edit'
    | 'remove'
    | 'delete'
    | 'deselect'
    | 'close'
    | 'panel'
    | 'placePanel'
    | 'copy'
    | 'paste'
    | 'duplicate'
    | 'help'
    | 'navOpen'
    | 'navMove'
    | 'navEnds'
    | 'navLetter'
    | 'navGo'
    | 'navClose';

/** Where a key works: the /map diagram, /map's geographic mode, the /geo page, the Devices or Upgrades page, or any other page. */
export type MapView = 'diagram' | 'geoMode' | 'geoPage' | 'devicesPage' | 'upgradesPage' | 'page';

type KeyDef = {
    keys: string[]; // as shown, one chip each
    label: string;
    views: MapView[]; // where the key works; the ? overlay lists only these
    adminOnly?: boolean; // left out of the ? overlay for other operators (the key does nothing for them)
};

const DIAGRAM: MapView[] = ['diagram'];
const MAP_PAGE: MapView[] = ['diagram', 'geoMode']; // /map, in either mode
const ZOOMABLE: MapView[] = ['diagram', 'geoPage']; // geographic mode has no zoom keys yet
const GEO_PAGE: MapView[] = ['geoPage'];
const EVERYWHERE: MapView[] = ['diagram', 'geoMode', 'geoPage', 'devicesPage', 'upgradesPage', 'page']; // every page (lib/appKeys)

const BACKSPACE = IS_MAC ? '⌫' : 'Backspace';
const DELETE = IS_MAC ? 'Fn+⌫' : 'Del';

export const KEYS: Record<KeyId, KeyDef> = {
    zoomIn: { keys: ['+'], label: 'Zoom in', views: ZOOMABLE },
    zoomOut: { keys: ['-'], label: 'Zoom out', views: ZOOMABLE },
    fit: { keys: ['0'], label: 'Fit the map to the window', views: ZOOMABLE },
    pan: { keys: ['←', '↑', '→', '↓'], label: 'Pan (on the diagram, while nothing is selected)', views: DIAGRAM },
    panGeo: { keys: ['←', '↑', '→', '↓'], label: 'Pan', views: GEO_PAGE },
    search: { keys: ['/'], label: 'Find a device', views: DIAGRAM },
    goTo: { keys: ['/'], label: 'Go to a place, coordinates or device', views: GEO_PAGE },
    listSearch: { keys: ['/'], label: 'Search the device list (Esc leaves it)', views: ['devicesPage', 'upgradesPage'] },
    maps: { keys: ['M'], label: 'Switch map', views: MAP_PAGE },
    filter: { keys: ['F'], label: 'Filter devices by status and type', views: GEO_PAGE },
    settings: { keys: ['S'], label: 'Map settings (tiles, and pulses on the Geo page)', views: ['geoMode', 'geoPage'] },
    open: { keys: ['O'], label: 'Open the selected device, map or link', views: MAP_PAGE },
    openTab: { keys: ['Shift+O'], label: 'Open it in a new tab', views: MAP_PAGE },
    edit: { keys: ['E'], label: 'Edit the selection', views: MAP_PAGE },
    remove: { keys: [BACKSPACE], label: 'Remove selected devices from this map (notes and links are deleted)', views: MAP_PAGE },
    delete: { keys: [DELETE], label: 'Delete the selection (devices everywhere)', views: MAP_PAGE },
    deselect: { keys: ['Esc'], label: 'Close the open dialog or menu, else clear the selection', views: MAP_PAGE },
    close: { keys: ['Esc'], label: 'Close the open panel or menu', views: GEO_PAGE },
    panel: { keys: ['I'], label: 'Show or hide the side panel (device or map tools)', views: MAP_PAGE },
    placePanel: { keys: ['I'], label: 'Show or hide Place devices', views: GEO_PAGE, adminOnly: true },
    copy: { keys: [modShortcut('C')], label: 'Copy selected notes', views: DIAGRAM },
    paste: { keys: [modShortcut('V')], label: 'Paste notes', views: DIAGRAM },
    duplicate: { keys: [modShortcut('D')], label: 'Duplicate selected notes', views: DIAGRAM },
    help: { keys: ['?'], label: 'Show these shortcuts', views: EVERYWHERE },
    // The left menu (NavRail), on every page.
    navOpen: { keys: ['G'], label: 'Open the menu, or move into it', views: EVERYWHERE },
    navMove: { keys: ['↑', '↓'], label: 'Next or previous page in the menu', views: EVERYWHERE },
    navEnds: { keys: ['Home', 'End'], label: 'First or last page in the menu', views: EVERYWHERE },
    navLetter: { keys: ['A–Z'], label: 'Next page in the menu starting with that letter', views: EVERYWHERE },
    navGo: { keys: ['Enter'], label: 'Open the page', views: EVERYWHERE },
    navClose: { keys: ['Esc'], label: 'Leave the menu, back to where you were', views: EVERYWHERE },
};

export const KEY_GROUPS: { title: string; ids: KeyId[] }[] = [
    { title: 'Go to', ids: ['navOpen', 'navMove', 'navEnds', 'navLetter', 'navGo', 'navClose'] },
    { title: 'Move around', ids: ['zoomIn', 'zoomOut', 'fit', 'pan', 'panGeo'] },
    { title: 'Find', ids: ['search', 'goTo', 'listSearch', 'maps', 'filter'] },
    { title: 'Selection', ids: ['open', 'openTab', 'edit', 'remove', 'delete', 'deselect'] },
    { title: 'View', ids: ['panel', 'placePanel', 'settings', 'close'] },
    { title: 'Notes', ids: ['copy', 'paste', 'duplicate'] },
    { title: 'Help', ids: ['help'] },
];

/** The key to show beside a menu item, e.g. "O" or "Del". */
export const keyHint = (id: KeyId): string => KEYS[id].keys.join(' ');
