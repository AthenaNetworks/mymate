import { LinkSimple, TreeStructure } from '@phosphor-icons/react';
import { CanvasMenu, type CanvasMenuItem } from './CanvasMenu';
import { closesLoop } from '../lib/parentLines';
import type { Device } from '../../../types';

/**
 * What a drag between two device cards meant, asked where it was dropped while parent lines are
 * shown: a link (as a drag always was), or one of the two as the other's parent. Each parent choice
 * says which parent it would replace, and is greyed out when it's already so or would close a loop.
 */
export function ConnectMenu({
    a,
    b,
    devices,
    x,
    y,
    onLink,
    onSetParent,
    onClose,
}: {
    a: Device; // where the drag started
    b: Device; // where it was dropped
    devices: Device[];
    x: number;
    y: number;
    onLink: () => void;
    onSetParent: (child: Device, parent: Device) => void;
    onClose: () => void;
}) {
    const parentItem = (parent: Device, child: Device): CanvasMenuItem => {
        const already = child.parent_device_id === parent.id;
        const loop = !already && closesLoop(devices, child.id, parent.id);
        return {
            key: `parent-${parent.id}`,
            label: `Make ${parent.name} the parent of ${child.name}`,
            detail: already
                ? 'Already its parent'
                : loop
                    ? `${parent.name} is below ${child.name}, so this would make a loop`
                    : child.parent_device_id !== null
                        ? `Replaces ${child.parent_name ?? 'its current parent'}`
                        : undefined,
            icon: <TreeStructure weight="light" className="h-4 w-4" style={{ color: 'var(--map-parent)' }} />,
            disabled: already || loop,
            onSelect: () => onSetParent(child, parent),
        };
    };
    return (
        <CanvasMenu
            x={x}
            y={y}
            wide
            onClose={onClose}
            items={[
                { key: 'link', label: 'Add a link...', detail: 'Pick the ports', icon: <LinkSimple weight="light" className="h-4 w-4 text-emerald-300" />, onSelect: onLink },
                'divider',
                parentItem(b, a), // dragged from a device to its parent, the way the arrow points
                parentItem(a, b),
            ]}
        />
    );
}
