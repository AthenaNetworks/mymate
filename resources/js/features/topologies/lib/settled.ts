import { relativeTime } from '../../../lib/relativeTime';
import type { CheckedDevice, Mark, Who } from '../api/topologies';
import { extraLinks, portText, recordedLinks } from './tree';

export const isSettled = (d: CheckedDevice) => d.mark?.stands === true;

/** Can't be verified only because it doesn't answer: that mends itself, so it isn't counted as a problem. */
export const isIdle = (d: CheckedDevice) => d.result === 'unverified' && (d.paused || d.status === 'down');

/** What the Problems tab counts: what there's something to do about. */
export const isProblem = (d: CheckedDevice) => extraLinks(d).length > 0 || (!['top', 'verified'].includes(d.result) && !isSettled(d) && !isIdle(d));

/** Whether there's a record to confirm: a parent, or a link to take one from. */
export const isRecorded = (d: CheckedDevice) => d.recorded.parent !== null || d.recorded.links.some((l) => l.device !== null);

/** "You", a name, or "A removed user". */
export const whoText = (user: Who, me: number | undefined) => (user === null ? 'A removed user' : user.id === me ? 'You' : user.name);

/** Who settled it before, for one that's back among the problems: "You confirmed this 12 days ago". */
export function backText(m: Mark, me: number | undefined): string {
    const [who, when] = [whoText(m.user, me), relativeTime(m.at)];
    if (m.kind === 'intended') return `${who} marked this as intended ${when}${m.found ? `, when it was on ${m.found}` : ''}`;
    return `${who} ${m.kind} this ${when}`;
}

/** What was settled, as a heading. */
export function settledText(d: CheckedDevice): string {
    if (d.mark?.kind === 'confirmed') return 'Confirmed by hand';
    if (d.mark?.kind === 'dismissed') return 'Dismissed for now';
    if (d.problems.includes('unrecorded')) return "It's meant not to be recorded";
    const parent = d.problems.some((p) => p === 'parent' || p === 'no_parent' || p === 'host');
    const link = d.problems.some((p) => p === 'link' || p === 'port' || p === 'member' || p === 'leg');
    return `The ${parent && link ? 'parent and link are' : link ? 'link is' : 'parent is'} meant to differ`;
}

/** The port it was said to be on, when no link has it: "On Bay 3 port 5, its own ether1". */
export function saidText(m: Mark): string | null {
    const p = m.place;
    if (!p || (p.port === null && p.own_port === null)) return null;
    return `On ${p.device.name}${p.port ? ` ${portText(p.port)}` : ''}${p.own_port ? `, its own ${portText(p.own_port)}` : ''}`;
}

/** What confirming the record says: "It's on MDF Core port 21." */
export function recordText(d: CheckedDevice): string {
    const p = d.recorded.parent;
    const l = d.recorded.links.find((x) => x.device !== null);
    if (l?.device && (p === null || p.id === l.device.id)) return `It's on ${l.device.name}${l.far_port ? ` ${portText(l.far_port)}` : ''}.`;
    return p ? `Its parent is ${p.name}${l?.device ? `, with a link to ${l.device.name}` : ''}.` : '';
}

/** Types that should have a link to what they're plugged into; for the rest, a parent is enough. */
export const wantsLink = (d: CheckedDevice) => !d.virtual && (['router', 'switch', 'ap', 'server'].includes(d.device_type) || recordedLinks(d)[0].device !== null);
