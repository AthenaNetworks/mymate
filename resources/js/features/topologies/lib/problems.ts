import type { CheckedDevice, Settled, Strength } from '../api/topologies';
import type { Sort } from '../../sites/components/SortTh';
import { byPlace, foundPlaces, recordedLinks, resultLabel, type Place } from './tree';

export type Col = 'name' | 'result' | 'parent' | 'link' | 'found' | 'evidence' | 'why' | 'note' | 'who';

/** The kinds of evidence, strongest first. */
export const KINDS: { value: Strength; label: string }[] = [
    { value: 'lldp', label: 'LLDP' },
    { value: 'mlag', label: 'Same MLAG id' },
    { value: 'only_mac', label: 'Only MAC on the port' },
    { value: 'shared', label: 'Other MACs on the port' },
    { value: 'once', label: 'Only read once' },
    { value: 'unsure', label: 'Not certain' },
];

const SETTLED: Settled[] = ['confirmed', 'intended', 'dismissed'];
const rank = (by: Strength) => KINDS.findIndex((k) => k.value === by);
/** The device first, then its port, so "Bay 2 port 7" comes before "Bay 2 port 18". */
const place = (p: Place): string[] => [p.device?.name ?? p.before, p.after];

/** What a column sorts by, most important first; null for a blank. */
function sortKey(d: CheckedDevice, col: Col): string[] | null {
    switch (col) {
        case 'name': return [d.name];
        case 'result': return d.mark?.stands ? [String(SETTLED.indexOf(d.mark.kind))] : [d.result === 'wrong' ? '0' : '1', resultLabel(d)];
        case 'parent': return d.recorded.parent && [d.recorded.parent.name];
        case 'link': return d.recorded.links.length > 0 ? place(recordedLinks(d)[0]) : null;
        case 'found': return d.found && place(foundPlaces(d)[0]);
        case 'evidence': return d.found && [String(rank(d.found.by)), String(d.found.others)];
        case 'why': return d.reason ? [d.reason] : null;
        case 'note': return d.mark?.note ? [d.mark.note] : null;
        // Newest first, in the order you'd read them.
        case 'who': return d.mark && [String(Number.MAX_SAFE_INTEGER - Date.parse(d.mark.at))];
    }
}

/** Sorted by a column, then by name. Blanks come last in either direction. */
export function sortProblems(devices: CheckedDevice[], { col, dir }: Sort<Col>): CheckedDevice[] {
    const keys = new Map(devices.map((d) => [d.id, sortKey(d, col)]));
    return [...devices].sort((a, b) => {
        const [x, y] = [keys.get(a.id), keys.get(b.id)];
        const name = byPlace.compare(a.name, b.name);
        if (!x || !y) return Number(!x) - Number(!y) || name;
        const by = x.reduce((r, part, i) => r || byPlace.compare(part, y[i] ?? ''), 0);
        return (dir === 'asc' ? by : -by) || name;
    });
}
