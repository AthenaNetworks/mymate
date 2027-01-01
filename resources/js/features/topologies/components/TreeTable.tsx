import { useMemo } from 'react';
import { CaretDown, CaretRight } from '@phosphor-icons/react';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { td, th } from '../../sites/lib/ui';
import type { CheckedDevice } from '../api/topologies';
import { useHistoryState } from '../lib/historyState';
import { inRow, macHit, withAbove } from '../lib/search';
import { buildTree, extraLinks, extraText, foundPlaces, nodeName, recordedLinks, recordedParent, type TreeNode } from '../lib/tree';
import { RowMenuCell, rowMenu, type DeviceMenuHandle } from './DeviceMenu';
import { DeviceName, Places, rowClick } from './DeviceLink';
import { ResultPills } from './ResultPill';

/** The network as found, one row a device, with what's recorded beside it. A search leaves what matches, with the devices above it. */
export function TreeTable({ devices, search, selected, onSelect, menu }: { search: string; devices: CheckedDevice[]; selected: number | null; onSelect: (id: number) => void; menu: DeviceMenuHandle }) {
    const [open, setOpen] = useHistoryState<ReadonlySet<string>>('unfolded', new Set());
    const [closed, setClosed] = useHistoryState<ReadonlySet<string>>('folded', new Set());
    // Searching shows everything unfolded, and leaves the folds as they were for afterwards.
    const matches = useMemo(() => (search ? new Set(devices.filter((d) => inRow(d, search, false)).map((d) => d.id)) : null), [devices, search]);
    const tree = useMemo(() => (matches ? buildTree(withAbove(devices, matches), null, false) : buildTree(devices, open)), [devices, matches, open]);

    const rows: { node: TreeNode; level: number }[] = [];
    const walk = (nodes: TreeNode[], level: number) => {
        for (const node of nodes) {
            rows.push({ node, level });
            if (matches || !closed.has(node.key)) walk(node.children, level + 1);
        }
    };
    walk(tree, 0);

    const flip = (set: ReadonlySet<string>, key: string) => {
        const next = new Set(set);
        if (!next.delete(key)) next.add(key);
        return next;
    };

    if (matches?.size === 0) return <p className="rounded-2xl bg-white/[0.02] p-5 text-sm text-white/70 ring-1 ring-white/[0.06]">No devices here match “{search}”.</p>;
    return (
        <div className="flex flex-col gap-3">
            {matches && <p className="text-sm text-white/70">{matches.size} of {devices.length} devices {matches.size === 1 ? 'matches' : 'match'}{rows.length > matches.size ? '. The ones above them are dimmed' : ''}.</p>}
            <div className="overflow-x-auto rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
                <table className="w-full min-w-[900px] table-fixed border-collapse">
                    <thead>
                        <tr className="border-b border-white/10">
                            <th scope="col" className={`${th} w-[33%]`}>Device</th>
                            <th scope="col" className={`${th} w-[17%]`}>Recorded parent</th>
                            <th scope="col" className={`${th} w-[24%]`}>Recorded link</th>
                            <th scope="col" className={`${th} w-[25%]`}>Found on the network</th>
                            <th scope="col" className={`${th} w-[190px]`}>Result</th>
                            <th scope="col" className="w-11"><span className="sr-only">Menu</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map(({ node, level }) => {
                            const d = node.device;
                            const folds = !matches && (node.group !== null || node.children.length > 0);
                            const isOpen = node.group ? open.has(node.key) : !closed.has(node.key);
                            const name = nodeName(node);
                            return (
                                <tr key={node.key} onContextMenu={node.group ? undefined : rowMenu(menu, d)} onClick={rowClick(() => (node.group ? setOpen(flip(open, node.key)) : onSelect(d.id)))} className={`group cursor-pointer border-b border-white/[0.05] last:border-0 ${!node.group && (selected === d.id || menu.openFor === d.id) ? 'bg-white/[0.05]' : 'hover:bg-white/[0.02]'} ${matches && !matches.has(d.id) ? 'opacity-60' : ''}`}>
                                    <th scope="row" className="px-3 py-2 text-left align-middle text-sm font-normal">
                                        <div className="flex min-w-0 items-center gap-2" style={{ paddingLeft: level * 20 }}>
                                            {folds ? (
                                                <button
                                                    type="button"
                                                    aria-expanded={isOpen}
                                                    aria-label={`${isOpen ? 'Fold' : 'Unfold'} ${name}`}
                                                    onClick={() => (node.group ? setOpen(flip(open, node.key)) : setClosed(flip(closed, node.key)))}
                                                    className="grid h-5 w-5 shrink-0 place-items-center rounded text-white/55 hover:text-white"
                                                >
                                                    {isOpen ? <CaretDown className="h-3.5 w-3.5" /> : <CaretRight className="h-3.5 w-3.5" />}
                                                </button>
                                            ) : (
                                                <span className="h-5 w-5 shrink-0" />
                                            )}
                                            {node.group ? (
                                                <>
                                                    <DeviceTypeBadge type={d.device_type} className="h-5 w-8" />
                                                    <span className="min-w-0 truncate font-semibold text-white">{name}</span>
                                                </>
                                            ) : <DeviceName device={d} open={selected === d.id} onSelect={onSelect} mac={macHit(d, search)} />}
                                        </div>
                                    </th>
                                    <td className={td}>{!node.group && d.result !== 'top' && <Places places={[recordedParent(d)]} ip={false} />}</td>
                                    <td className={`${td} break-words`}>
                                        {!node.group && d.result !== 'top' && <Places places={recordedLinks(d)} ip={false} />}
                                        {!node.group && extraLinks(d).length > 0 && <div className="text-xs text-amber-300">+ {extraText(d)}</div>}
                                    </td>
                                    <td className={`${td} break-words`}><Places places={node.group && d.found ? [{ before: 'On ', device: d.found.device, after: '' }] : foundPlaces(d)} ip={false} /></td>
                                    <td className={td}><ResultPills device={d} /></td>
                                    <RowMenuCell menu={menu} device={node.group ? null : d} />
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
