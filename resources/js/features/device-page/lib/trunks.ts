import type { NetworkInterface } from '../../../types';

export interface Trunk {
    members: NetworkInterface[];
    up: number;
    // The list includes members that are down. False: the device may leave those out.
    complete: boolean;
    // How many members should be up: all of them, unless it was told to expect fewer.
    expected: number;
    // The trunk still works, but on fewer members than expected.
    degraded: boolean;
    // False: down, never seen up, and no member is up either. An empty slot a switch always lists, or
    // a bond waiting for its first cable. One with a member up is worth seeing: it should have come up.
    inUse: boolean;
    // What the trunk could carry with every member up; null when no member's speed is known.
    fullMbps: number | null;
}

/** The device's trunks by interface id, each with its member ports. */
export function trunksOf(ifaces: NetworkInterface[]): Map<number, Trunk> {
    const out = new Map<number, Trunk>();
    for (const t of ifaces) {
        if (!t.is_aggregate) continue;
        const members = ifaces.filter((i) => i.aggregate_interface_id === t.id);
        const expected = Math.min(t.expected_members ?? members.length, members.length);
        const fastest = Math.max(0, ...members.map((m) => m.speed_mbps ?? 0));
        out.set(t.id, {
            members,
            up: members.filter((m) => m.oper_status === 'up').length,
            complete: t.members_complete === true,
            expected,
            degraded: t.oper_status === 'up' && members.filter((m) => m.oper_status !== 'down').length < expected,
            inUse: t.trunk_seen_up_at != null || t.oper_status !== 'down' || members.some((m) => m.oper_status === 'up'),
            fullMbps: fastest > 0 ? fastest * members.length : null,
        });
    }
    return out;
}

/** "2 of 2", or without a complete list just what's up, so a short list never reads as a full one. */
export function trunkLabel(t: Trunk): string {
    if (t.members.length === 0) return 'members unknown';
    const expected = t.expected < t.members.length ? ` · ${t.expected} expected` : '';
    return (t.complete ? `${t.up} of ${t.members.length}` : `${t.up} up, maybe more`) + expected;
}

export function trunkHint(t: Trunk): string {
    if (t.members.length === 0) return "This device doesn't say which ports are in this trunk.";
    const base = `${t.up} of ${t.members.length} member ports up${t.expected < t.members.length ? `, and only ${t.expected} expected` : ''}.`;
    return t.complete ? base : `${base} This device may leave out members that are down, so some could be missing. On a MikroTik, adding a RouterOS login to the device fixes that.`;
}

/** A member that is down while enough others are up: a spare port, not a fault. */
export function isSpare(t: Trunk, member: NetworkInterface): boolean {
    return member.oper_status === 'down' && t.expected < t.members.length && t.members.filter((m) => m.oper_status !== 'down').length >= t.expected;
}
