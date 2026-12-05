import type { NetworkMap, SubnetFill, SubnetPlacement } from '../../../types';

/** Where on its map a device added from discovery goes - see App\Support\MapPlacement. */
export const PLACEMENTS: { value: SubnetPlacement; label: string }[] = [
    { value: 'right', label: 'Down the right-hand column' },
    { value: 'left', label: 'Down the left-hand column' },
    { value: 'bottom', label: 'Along the bottom row' },
    { value: 'top', label: 'Along the top row' },
];

/** Fill gaps in the outermost column/row of cards, or start a new one beyond everything. */
export const FILLS: { value: SubnetFill; label: string }[] = [
    { value: 'gaps', label: 'Fill gaps in that column/row' },
    { value: 'new', label: 'Start a new column/row' },
];

/**
 * The map the server treats as the default (Map::default()): the one marked default, else the
 * oldest. A range with no map of its own sends its devices here.
 */
export function defaultMapOf(maps: NetworkMap[]): NetworkMap | undefined {
    return maps.find((m) => m.is_default) ?? [...maps].sort((a, b) => a.id - b.id)[0];
}

/** Maps parent-first, indented by depth, for the "add devices to" pickers. */
export function mapsInTreeOrder(maps: NetworkMap[]): { map: NetworkMap; depth: number }[] {
    const ids = new Set(maps.map((m) => m.id));
    const children = new Map<number | null, NetworkMap[]>();
    for (const m of maps) {
        const parent = m.parent_map_id !== null && ids.has(m.parent_map_id) ? m.parent_map_id : null;
        children.set(parent, [...(children.get(parent) ?? []), m]);
    }
    const out: { map: NetworkMap; depth: number }[] = [];
    const seen = new Set<number>();
    const walk = (parent: number | null, depth: number) => {
        for (const m of [...(children.get(parent) ?? [])].sort((a, b) => a.position - b.position || a.name.localeCompare(b.name))) {
            if (seen.has(m.id)) continue;
            seen.add(m.id);
            out.push({ map: m, depth });
            walk(m.id, depth + 1);
        }
    };
    walk(null, 0);
    return out;
}
