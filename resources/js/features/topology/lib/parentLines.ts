import { createContext } from 'react';
import type { Edge } from '@xyflow/react';
import type { ParentEdgeData } from '../edges/ParentEdge';
import type { UtilEdgeData } from '../edges/UtilEdge';
import type { Device } from '../../../types';

/**
 * The Links and Parents toggles on the map toolbar, and the lines they draw.
 *
 * Both work on the edges on their way to React Flow, never on the canvas's own edge state, so a
 * toggle can't disturb the live link colours in there.
 */

const PREFIX = 'parent:';

/** Parent lines are keyed by the child: a device has at most one parent. */
export const isParentEdge = (e: { type?: string }): boolean => e.type === 'parent';
export const childOfParentEdge = (id: string): number => Number(id.slice(PREFIX.length));

/** device id -> parent id, for the devices whose parent is drawn on the same map. */
export function parentsOnMap(devices: Device[]): Map<number, number> {
    const here = new Set(devices.map((d) => d.id));
    const out = new Map<number, number>();
    for (const d of devices) {
        if (d.parent_device_id !== null && d.parent_device_id !== d.id && here.has(d.parent_device_id)) out.set(d.id, d.parent_device_id);
    }
    return out;
}

/**
 * The edges as the two toggles want them.
 *
 * Hidden links stay in the list (React Flow's `hidden`), so whatever asks the canvas which links a
 * device has still gets them. They can't be selected or deleted from the keyboard: nobody should
 * lose a link they can't see.
 *
 * Where a link joins a device and its parent, the link itself is marked (UtilEdge outlines it and
 * points it at the parent) and no separate parent line is drawn. With links hidden, every parent
 * gets its own line.
 */
export function withLineToggles(edges: Edge[], show: { links: boolean; parents: boolean }, parentOf: Map<number, number>, selectedDeviceId: number | null): Edge[] {
    const matched = new Set<number>(); // children whose parent line is carried by a link
    const out = edges.map((e) => {
        if (e.type !== 'util' && e.type !== 'mapLink') return e;
        if (!show.links) return { ...e, hidden: true, selected: false, selectable: false, deletable: false };
        if (!show.parents || e.type !== 'util') return e;
        const a = Number(e.source);
        const b = Number(e.target);
        const parentEnd: UtilEdgeData['parentEnd'] = parentOf.get(a) === b ? 'target' : parentOf.get(b) === a ? 'source' : undefined;
        if (!parentEnd) return e;
        matched.add(parentEnd === 'target' ? a : b);
        return { ...e, data: { ...e.data, parentEnd } };
    });
    if (!show.parents) return out;
    for (const [child, parent] of parentOf) {
        if (matched.has(child)) continue;
        const data: ParentEdgeData = { dimmed: selectedDeviceId !== null && selectedDeviceId !== child && selectedDeviceId !== parent };
        out.push({
            id: `${PREFIX}${child}`,
            source: String(child),
            target: String(parent),
            type: 'parent',
            selectable: false,
            deletable: false,
            reconnectable: false,
            focusable: false,
            data,
        });
    }
    return out;
}

/** Would `parentId` as the parent of `deviceId` close a loop, going by the devices given? The
 *  server has the last word: the chain can run through devices on other maps. */
export function closesLoop(devices: Device[], deviceId: number, parentId: number): boolean {
    const up = new Map(devices.map((d) => [d.id, d.parent_device_id]));
    const seen = new Set<number>();
    for (let cur: number | null | undefined = parentId; cur != null && !seen.has(cur); cur = up.get(cur)) {
        if (cur === deviceId) return true;
        seen.add(cur);
    }
    return false;
}

/** A device's parent that isn't on the map being shown. */
export type OffMapParent = { name: string | null; mapId: number | null; mapName: string | null };

/** device id -> its off-map parent, read by the device cards. Null while parents are hidden, and
 *  on the canvases that don't draw parents (geographic mode, wallboards). */
export const OffMapParents = createContext<Map<number, OffMapParent> | null>(null);
