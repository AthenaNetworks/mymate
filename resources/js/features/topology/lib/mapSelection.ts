import type { Edge, Node } from '@xyflow/react';
import { devicePath, openDevicePage } from '../../device-page/lib/location';
import { mapPath, setActiveMap } from '../../../lib/shellStore';

/**
 * What is selected on a map canvas (the diagram or geographic mode), by kind, read from React
 * Flow's own `selected` flags. Node and edge ids follow the canvases' conventions: a device is its
 * id, the rest carry a prefix (`note:`, `portal:`, `childmap:`, `image:`; edges `maplink:`, and a
 * device link is its id). Collapsed geo stacks and the read-only edges aren't selectable items.
 * Links count only when picked on their own (see below).
 */
export type MapSelection = {
    devices: number[];
    notes: number[];
    portals: number[]; // inter-map link ids
    childMaps: number[];
    images: number[];
    links: number[]; // device links (util edges)
    mapLinks: number[]; // drawn links between child maps
};

const after = (id: string, prefix: string) => (id.startsWith(prefix) ? Number(id.slice(prefix.length)) : NaN);

export function readSelection(nodes: Node[], edges: Edge[]): MapSelection {
    const sel: MapSelection = { devices: [], notes: [], portals: [], childMaps: [], images: [], links: [], mapLinks: [] };
    for (const n of nodes) {
        if (!n.selected) continue;
        if (n.type === 'device') sel.devices.push(Number(n.id));
        else if (n.type === 'note') sel.notes.push(after(n.id, 'note:'));
        else if (n.type === 'portal') sel.portals.push(after(n.id, 'portal:'));
        else if (n.type === 'childmap') sel.childMaps.push(after(n.id, 'childmap:'));
        else if (n.type === 'image') sel.images.push(after(n.id, 'image:'));
    }
    // A box selection also selects every link on the boxed cards, including links leading out of
    // the box. Those weren't chosen, so a link only counts here when neither end is selected; the
    // ones on selected devices are found separately (linksTouching) where they matter.
    const picked = new Set(nodes.filter((n) => n.selected).map((n) => n.id));
    for (const e of edges) {
        if (!e.selected || picked.has(e.source) || picked.has(e.target)) continue;
        if (e.type === 'util') sel.links.push(Number(e.id));
        else if (e.type === 'mapLink') sel.mapLinks.push(after(e.id, 'maplink:'));
    }
    return sel;
}

/** Every device link drawn on the canvas with an end on one of `deviceIds`. */
export function linksTouching(edges: Edge[], deviceIds: number[]): number[] {
    const ids = new Set(deviceIds.map(String));
    return edges.filter((e) => e.type === 'util' && (ids.has(e.source) || ids.has(e.target))).map((e) => Number(e.id));
}

export type SoleItem = { kind: Exclude<keyof MapSelection, never>; id: number };

/** The one selected thing, or null when nothing or more than one thing is selected. */
export function soleItem(sel: MapSelection): SoleItem | null {
    let found: SoleItem | null = null;
    for (const kind of Object.keys(sel) as (keyof MapSelection)[]) {
        for (const id of sel[kind]) {
            if (found) return null;
            found = { kind, id };
        }
    }
    return found;
}

/** Open a device's page here, or in a new tab (Shift+O, or a modified click on a menu item). */
export function openDevice(id: number, newTab = false): void {
    if (newTab) window.open(devicePath(id), '_blank', 'noopener');
    else openDevicePage(id);
}

/** Switch the map view to another map, or open it in a new tab. */
export function openMap(id: number, name?: string, newTab = false): void {
    if (newTab) window.open(mapPath(id, name), '_blank', 'noopener');
    else setActiveMap(id);
}
