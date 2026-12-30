import type { CheckedDevice } from '../api/topologies';
import { foundPlaces, placeText, recordedLinks, recordedParent, type Place } from './tree';

export const cleaned = (text: string) => text.trim().toLowerCase();

/** The hex digits of what could be (part of) a MAC, however it's written. Null for a name, a port or an IP. */
function macPart(q: string): string | null {
    return /^([0-9a-f]{2}[:-])+[0-9a-f]{0,2}$|^[0-9a-f]{4}\.[0-9a-f]{0,4}(\.[0-9a-f]{0,4})?$|^[0-9a-f]{6,12}$/.test(q) ? q.replace(/[^0-9a-f]/g, '') : null;
}

/** The device's MAC with this in it, to show beside a name that doesn't have it. */
export function macHit(d: CheckedDevice, q: string): string | null {
    const part = macPart(q);
    return part === null ? null : (d.macs.find((m) => m.replaceAll(':', '').includes(part)) ?? null);
}

/** Whether it's the device itself: its name, address or MAC. */
export const isDevice = (d: CheckedDevice, q: string) => d.name.toLowerCase().includes(q) || (d.mgmt_ip ?? '').includes(q) || macHit(d, q) !== null;

/** Whether it's anywhere in a device's row: the device, or the places it's recorded and found at. `ips`: the row shows their addresses. */
export function inRow(d: CheckedDevice, q: string, ips: boolean): boolean {
    if (isDevice(d, q)) return true;
    const has = (p: Place) => p.device !== null && (placeText(p).toLowerCase().includes(q) || (ips && (p.device.mgmt_ip ?? '').includes(q)));
    return d.result !== 'top' && [recordedParent(d), ...recordedLinks(d), ...foundPlaces(d)].some(has);
}

/** The devices to show in the tree: the ones that match, and the ones above them. */
export function withAbove(devices: CheckedDevice[], matches: ReadonlySet<number>): CheckedDevice[] {
    const byId = new Map(devices.map((d) => [d.id, d]));
    const keep = new Set<number>();
    for (const id of matches) {
        for (let d = byId.get(id); d && !keep.has(d.id); d = d.tree_parent_id !== null ? byId.get(d.tree_parent_id) : undefined) keep.add(d.id);
    }
    return devices.filter((d) => keep.has(d.id));
}
