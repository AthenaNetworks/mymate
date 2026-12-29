import type { Change, ChangeEnd, CheckedDevice, Preview } from '../api/topologies';
import { portText } from './tree';

export const deviceCount = (n: number) => `${n} ${n === 1 ? 'device' : 'devices'}`;

function endText(e: ChangeEnd, own: boolean): string {
    const near = own && e.own_port ? ` to ${portText(e.own_port)}` : '';
    return e.port ? `${e.device.name} ${portText(e.port)}${near}` : `${e.device.name}${near}, no port`;
}

/** A change as its old and new value. The device's own port is left out when it stays the same. */
export function changeText(c: Change): { label: string; before: string | null; after: string | null } {
    if (c.kind === 'parent') return { label: 'Parent', before: c.before?.device.name ?? 'none', after: c.after?.device.name ?? 'none' };
    if (c.kind === 'link_remove') return { label: 'Remove', before: c.before ? `Extra link to ${endText(c.before, false)}` : 'Extra link', after: null };
    const own = c.kind === 'link_add' || c.before?.own_port !== c.after?.own_port;
    return { label: c.kind === 'link_add' ? 'New link' : 'Link', before: c.before && endText(c.before, own), after: c.after && endText(c.after, own) };
}

/** The same as something to do: "Move the link to Bay 2 port 49". */
export function changeTodo(c: Change): string {
    const { after } = changeText(c);
    if (c.kind === 'parent') return `Set the parent to ${after}`;
    if (c.kind === 'link_remove') return `Remove the extra link to ${c.before?.device.name ?? 'it'}`;
    if (c.kind === 'link_add') return `Add a link to ${after}`;
    return c.before?.device.id === c.after?.device.id && !c.before?.port ? `Set the link's ports: ${after}` : `Move the link to ${after}`;
}

/** "2 links corrected, 1 added. 4 parents set." */
export function changeSummary(changes: Change[]): string {
    const n = (kind: Change['kind']) => changes.filter((c) => c.kind === kind).length;
    const links: string[] = [];
    for (const [count, verb] of [[n('link_set'), 'corrected'], [n('link_add'), 'added'], [n('link_remove'), 'removed']] as const) {
        if (count > 0) links.push(`${count}${links.length === 0 ? (count === 1 ? ' link' : ' links') : ''} ${verb}`);
    }
    const parents = n('parent');
    return [links.join(', '), parents > 0 ? `${parents} ${parents === 1 ? 'parent' : 'parents'} set` : ''].filter(Boolean).map((t) => `${t}.`).join(' ');
}

/** How sure the network is, for the Evidence column. */
export function strengthText(found: NonNullable<CheckedDevice['found']>): string {
    switch (found.by) {
        case 'lldp': return 'LLDP';
        case 'mlag': return 'Same MLAG id';
        case 'only_mac': return 'Only MAC on the port';
        case 'shared': return `${found.others} other ${found.others === 1 ? 'MAC' : 'MACs'} on the port`;
        case 'once': return 'Only read once';
        case 'unsure': return 'Not certain';
    }
}

const NAMED = 4;

/** Whose down alerts are held back by one parent, in a sentence. */
export function alertText({ parent, devices }: Preview['alerts'][number]): string {
    const names = devices.slice(0, NAMED).map((d) => (d.behind > 0 ? `${d.name} (and the ${d.behind === 1 ? 'device' : `${d.behind} devices`} behind it)` : d.name));
    if (devices.length > NAMED) names.push(`${devices.length - NAMED} more`);
    const list = names.length > 1 ? `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}` : names[0];
    const other = devices.filter((d) => d.other_way !== null);
    const caveat = other.length === 0 ? '' : other.length === 1 && devices.length === 1
        ? ` It's also on ${other[0].other_way}, so it may still be up then.`
        : ` ${other.length === 1 ? `${other[0].name} is` : `${other.length} of them are`} also on ${other[0].other_way}, so may still be up then.`;
    return `While ${parent.name} is down, down alerts are held back for ${list}.${caveat}`;
}
