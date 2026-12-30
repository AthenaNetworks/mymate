import type { CheckedDevice, DeviceRef, Leg, PortInfo, Problem } from '../api/topologies';

/** A device in the tree, or a run of alike devices folded into one row. */
export interface TreeNode {
    key: string;
    device: CheckedDevice;
    /** The devices it stands for, when it's a folded run; `device` is then the first of them. */
    group: CheckedDevice[] | null;
    children: TreeNode[];
}

const TYPE_ORDER: Record<string, number> = { router: 0, switch: 1, ap: 2, server: 3 };
export const byPlace = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

/** More than this many alike devices side by side are folded into one. */
const FOLD_AT = 4;

/**
 * The checked devices as a tree. Devices with nothing under them that share a parent, a type and a
 * result are folded into one node ("7 access points"), unless `open` names that node. One with an
 * extra link or an MLAG leg down stays out, so that shows. `fold` is off while searching.
 */
export function buildTree(devices: CheckedDevice[], open: ReadonlySet<string> | null, fold = true): TreeNode[] {
    const here = new Set(devices.map((d) => d.id));
    const childrenOf = new Map<number | null, CheckedDevice[]>();
    for (const d of devices) {
        const up = d.tree_parent_id !== null && here.has(d.tree_parent_id) ? d.tree_parent_id : null;
        childrenOf.set(up, [...(childrenOf.get(up) ?? []), d]);
    }
    const build = (up: number | null): TreeNode[] => {
        const kids = [...(childrenOf.get(up) ?? [])].sort(
            (a, b) =>
                Number(b.result === 'top') - Number(a.result === 'top') ||
                Number(childrenOf.has(b.id)) - Number(childrenOf.has(a.id)) ||
                (TYPE_ORDER[a.device_type] ?? 9) - (TYPE_ORDER[b.device_type] ?? 9) ||
                byPlace.compare(a.found?.port ?? '~', b.found?.port ?? '~') ||
                byPlace.compare(a.name, b.name),
        );
        const alike = (d: CheckedDevice) => (!fold || childrenOf.has(d.id) || extraLinks(d).length > 0 || downLegs(d).length > 0 ? null : `${up ?? 'top'}:${d.device_type}:${d.result}:${d.problems.join()}`);
        const runs = new Map<string, CheckedDevice[]>();
        for (const d of kids) {
            const k = alike(d);
            if (k) runs.set(k, [...(runs.get(k) ?? []), d]);
        }
        const out: TreeNode[] = [];
        for (const d of kids) {
            const k = alike(d);
            const run = k ? runs.get(k)! : [];
            if (k && run.length >= FOLD_AT) {
                if (run[0] === d) out.push({ key: k, device: d, group: run, children: open?.has(k) ? run.map(single) : [] });
                continue;
            }
            out.push({ ...single(d), children: build(d.id) });
        }
        return out;
    };
    return build(null);
}

const single = (d: CheckedDevice): TreeNode => ({ key: String(d.id), device: d, group: null, children: [] });

const PLURAL: Record<string, string> = { router: 'routers', switch: 'switches', ap: 'access points', server: 'servers', internet: 'internet devices', unknown: 'other devices' };

export function nodeName(n: TreeNode): string {
    return n.group ? `${n.group.length} ${PLURAL[n.device.device_type] ?? 'devices'}` : n.device.name;
}

/** The result in a word or two. */
export function resultLabel(d: Pick<CheckedDevice, 'result' | 'problems'>): string {
    if (d.result === 'wrong') {
        const names: Partial<Record<Problem, string>> = { link: 'Wrong link', parent: 'Wrong parent', port: 'Wrong port' };
        return d.problems.includes('link') && d.problems.includes('parent') ? 'Wrong parent and link' : (names[d.problems[0]] ?? 'Wrong');
    }
    if (d.result === 'incomplete') {
        const names: Partial<Record<Problem, string>> = { unrecorded: 'Not recorded', port: 'Port missing', member: 'On a member port', leg: 'Second leg missing', link: 'No link', host: 'No host', no_parent: 'No parent' };
        return names[d.problems[0]] ?? 'Incomplete';
    }
    return { top: 'Top', verified: 'Verified', unverified: "Can't verify", confirmed: 'Confirmed', intended: 'Intended', dismissed: 'Dismissed' }[d.result];
}

/** "ether3" speaks for itself; "21" and "1/0/4" need the word. */
export const portText = (port: string) => (/^\d/.test(port) ? `port ${port}` : port);

/** A place something is recorded or found at. `device` is null when it's gone, or there is no place. */
export interface Place {
    before: string;
    device: DeviceRef | null;
    after: string;
    /** `bad`: not where the network shows it. `missing`: there should be one. `none`: there isn't one, and that's fine or can't be told. */
    tone?: 'bad' | 'missing' | 'none';
}

export const placeText = (p: Place) => `${p.before}${p.device?.name ?? ''}${p.after}`;
const words = (text: string): Place[] => [{ before: text, device: null, after: '' }];

const portsText = (port: string | null, own: string | null, missing: boolean) =>
    `${port ? ` ${portText(port)}` : missing ? ' port ?' : ''}${own ? ` to ${port && /^\d/.test(port) ? own : portText(own)}` : ''}`;

/** "2 of 2 up", for a trunk whose member ports are known. Nothing for one with a single port that's up. */
export function trunkText(info: PortInfo | null | undefined): string | null {
    const t = info?.trunk;
    if (!t || (t.total === 1 && t.up === 1 && t.complete)) return null;
    return `${t.up} of ${t.total} up${t.complete ? '' : ', maybe more'}`;
}

/** The legs of an MLAG trunk that are down. One that has never been up isn't in use, so it doesn't count. */
export const downLegs = (d: CheckedDevice): Leg[] => d.found?.legs.filter((l) => l.in_use && l.status === 'down') ?? [];

const legState = (l: Leg) => {
    const state = !l.in_use && l.status !== 'up' ? 'not in use' : l.status === 'down' ? 'down' : trunkText(l.info);
    return state ? ` (${state})` : '';
};

/** The link My Mate has recorded, or one to each switch of an MLAG pair. */
export function recordedLinks(d: CheckedDevice): Place[] {
    const legs = d.found?.legs.map((l) => l.device.id) ?? [];
    const both = legs.map((id) => d.recorded.links.find((l) => l.device?.id === id && !l.extra)).filter((l) => l !== undefined);
    const links = both.length > 1 ? both : d.recorded.links.slice(0, 1);
    if (links.length === 0) return [{ before: 'none', device: null, after: '', tone: d.changes.some((c) => c.kind === 'link_add') ? 'missing' : 'none' }];
    const moved = new Set(d.result === 'wrong' ? d.changes.filter((c) => c.kind === 'link_set').map((c) => c.link_id) : []);
    return links.map((l) => ({ before: l.device ? '' : 'a removed device', device: l.device, after: portsText(l.far_port, l.own_port, true), tone: moved.has(l.id) ? 'bad' : undefined }));
}

export function recordedParent(d: CheckedDevice): Place {
    const p = d.recorded.parent;
    if (p) return { before: '', device: p, after: '', tone: d.result === 'wrong' && d.problems.includes('parent') ? 'bad' : undefined };
    return { before: 'none', device: null, after: '', tone: (['wrong', 'incomplete'].includes(d.result) && d.problems.some((x) => x === 'no_parent' || x === 'unrecorded' || x === 'host')) ? 'missing' : 'none' };
}

export const placesText = (places: Place[]) => places.map(placeText).join('; ');

/** Links to the same device as the one that matches the network, but with no port: probably left over. */
export const extraLinks = (d: CheckedDevice) => d.recorded.links.filter((l) => l.extra);

export function extraText(d: CheckedDevice): string {
    const n = extraLinks(d).length;
    return `${n} extra ${n === 1 ? 'link' : 'links'}, no port`;
}

export function foundPlaces(d: CheckedDevice): Place[] {
    if (d.result === 'top') return words('Top of this network');
    if (!d.found) return words('Not found');
    const { legs, own_port: own } = d.found;
    if (legs.length > 1) {
        return legs.map((l, i) => ({ before: '', device: l.device, after: ` ${portText(l.port)}${legState(l)}${own && i === legs.length - 1 ? ` to ${portText(own)}` : ''}` }));
    }
    const up = trunkText(d.found.port_info) ?? trunkText(d.found.own_port_info);
    return [{ before: '', device: d.found.device, after: `${portsText(d.found.port, own, false)}${up ? ` (${up})` : ''}` }];
}

export const foundText = (d: CheckedDevice) => foundPlaces(d).map(placeText).join(' + ');

/** How many devices are behind each one, all the way down. */
export function countBehind(devices: CheckedDevice[]): Map<number, number> {
    const up = new Map(devices.map((d) => [d.id, d.tree_parent_id]));
    const out = new Map<number, number>();
    for (const d of devices) {
        for (let p = d.tree_parent_id, i = 0; p != null && up.has(p) && i < 100; p = up.get(p) ?? null, i++) out.set(p, (out.get(p) ?? 0) + 1);
    }
    return out;
}
