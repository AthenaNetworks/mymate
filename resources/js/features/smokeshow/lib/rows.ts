import type { SmokeDevice } from '../api/smokeshow';

/** One graph in the list: a device, or a run of alike ones folded into one. */
export interface SmokeRow {
    key: string;
    device: SmokeDevice;
    /** The devices it stands for, when it's folded; `device` is then the first of them. */
    group: SmokeDevice[] | null;
    open: boolean;
    depth: number;
    hasBelow: boolean;
    /** Nothing says where it is: listed after the rest. */
    loose: boolean;
}

const TYPE_ORDER: Record<string, number> = { internet: 0, router: 1, switch: 2, ap: 3, server: 4 };
const natural = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

/** This many alike devices side by side are folded into one, as on the Topologies page. */
const FOLD_AT = 4;

export const plainRow = (device: SmokeDevice): SmokeRow => ({ key: String(device.id), device, group: null, open: false, depth: 0, hasBelow: false, loose: false });

/**
 * The devices in topology order, each under the one it connects through. Devices with nothing
 * under them that share a parent and a type are folded, unless `open` names the run. One that's
 * down stays out, so it shows.
 */
export function topologyRows(devices: SmokeDevice[], open: ReadonlySet<string>): SmokeRow[] {
    const here = new Set(devices.map((d) => d.id));
    const under = new Map<number | null, SmokeDevice[]>();
    for (const d of devices) {
        const up = d.tree_parent_id !== null && here.has(d.tree_parent_id) ? d.tree_parent_id : null;
        under.set(up, [...(under.get(up) ?? []), d]);
    }
    const order = (a: SmokeDevice, b: SmokeDevice) =>
        Number(under.has(b.id)) - Number(under.has(a.id)) ||
        (TYPE_ORDER[a.device_type] ?? 9) - (TYPE_ORDER[b.device_type] ?? 9) ||
        natural.compare(a.tree_port ?? '~', b.tree_port ?? '~') ||
        natural.compare(a.name, b.name) ||
        a.id - b.id;

    const rows: SmokeRow[] = [];
    const add = (list: SmokeDevice[], up: number | null, depth: number) => {
        const run = (d: SmokeDevice) => (up === null || under.has(d.id) || (d.status === 'down' && !d.paused) ? null : `${up}:${d.device_type}${d.paused ? ':paused' : ''}`);
        const runs = new Map<string, SmokeDevice[]>();
        for (const d of list) {
            const k = run(d);
            if (k) runs.set(k, [...(runs.get(k) ?? []), d]);
        }
        for (const d of [...list].sort(order)) {
            const k = run(d);
            const alike = k ? (runs.get(k) ?? []) : [];
            if (k && alike.length >= FOLD_AT) {
                const sorted = [...alike].sort(order);
                if (sorted[0] !== d) continue;
                rows.push({ key: k, device: d, group: sorted, open: open.has(k), depth, hasBelow: false, loose: false });
                if (open.has(k)) for (const m of sorted) rows.push({ ...plainRow(m), depth: depth + 1 });
                continue;
            }
            const kids = under.get(d.id);
            rows.push({ ...plainRow(d), depth, hasBelow: !!kids });
            if (kids) add(kids, d.id, depth + 1);
        }
    };
    // A lone internet device or router is the top of something; anything else alone isn't placed.
    const top = under.get(null) ?? [];
    const loose = (d: SmokeDevice) => !under.has(d.id) && d.device_type !== 'internet' && d.device_type !== 'router';
    add(top.filter((d) => !loose(d)), null, 0);
    for (const d of top.filter(loose).sort(order)) rows.push({ ...plainRow(d), loose: true });
    return rows;
}

/** A device and everything behind it, of those shown. */
export function behind(devices: SmokeDevice[], root: number): SmokeDevice[] {
    const keep = new Set([root]);
    for (let grew = true; grew; ) {
        grew = false;
        for (const d of devices) {
            if (d.tree_parent_id === null || keep.has(d.id) || !keep.has(d.tree_parent_id)) continue;
            keep.add(d.id);
            grew = true;
        }
    }
    return devices.filter((d) => keep.has(d.id));
}

const PLURAL: Record<string, string> = { router: 'routers', switch: 'switches', ap: 'access points', server: 'servers', internet: 'internet devices', unknown: 'other devices' };

export const rowName = (r: SmokeRow) => (r.group ? `${r.group.length} ${PLURAL[r.device.device_type] ?? 'devices'}` : r.device.name);
