import { ArrowCounterClockwise, ArrowSquareOut } from '@phosphor-icons/react';
import { CanvasMenu, type CanvasMenuItem } from './CanvasMenu';
import { keyHint } from '../lib/shortcuts';

/** Where a right-click opened the menu, and on which inter-map portal (by link id). */
export type PortalMenuState = { linkId: number; x: number; y: number };

/**
 * Right-click menu for an inter-map portal (the purple card a link to another map ends on).
 * A portal nobody has moved sits next to its device and follows it; once dragged - alone or as
 * part of a group - it stays put. Reset position forgets that, so it follows its device again.
 * Go to (O) is for everyone; Reset position is a position change, so admin-only (the caller
 * leaves `onReset` out otherwise).
 */
export function MapPortalMenu({
    deviceName,
    mapName,
    pinned,
    x,
    y,
    onOpenMap,
    onReset,
    onClose,
}: {
    deviceName: string;
    mapName: string;
    pinned: boolean; // has a saved position on this map
    x: number;
    y: number;
    onOpenMap: (() => void) | null; // null when the far end is on no map
    onReset?: () => void;
    onClose: () => void;
}) {
    const items: CanvasMenuItem[] = [
        ...(onOpenMap
            ? [{ key: 'open', label: `Go to ${mapName}`, icon: <ArrowSquareOut weight="light" className="h-4 w-4 text-indigo-300" />, shortcut: keyHint('open'), onSelect: onOpenMap }]
            : []),
        ...(onReset
            ? [{
                  key: 'reset',
                  label: 'Reset position',
                  icon: <ArrowCounterClockwise weight="light" className="h-4 w-4 text-emerald-300" />,
                  disabled: !pinned,
                  title: pinned ? 'Put it back next to its device, so it moves with it again' : 'Already next to its device, and moves with it',
                  onSelect: onReset,
              }]
            : []),
    ];
    return (
        <CanvasMenu
            x={x}
            y={y}
            heading={deviceName}
            subheading={`Link to ${mapName}`}
            footnote={pinned || !onReset ? undefined : 'Already follows its device.'}
            items={items}
            onClose={onClose}
        />
    );
}
