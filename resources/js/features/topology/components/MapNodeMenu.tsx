import { useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { AppWindow, ArrowCircleUp, ArrowSquareOut, CaretRight, CircleNotch, ClipboardText, Copy, CopySimple, EyeSlash, Eraser, Globe, LinkBreak, LockSimple, MapTrifold, Path, PencilSimple, Terminal, TrashSimple, TreeStructure } from '@phosphor-icons/react';
import { StatusDot } from '../../../components/StatusDot';
import { httpUrl, httpsUrl, sshUrl, winboxUrl } from '../../../lib/deviceLinks';
import { UPGRADE_IN_PROGRESS, type Device } from '../../../types';
import { ATTRIBUTE_LABEL, attributeOf, type DeviceAttributeClip, type DeviceAttributeKind } from '../../../lib/deviceAttributeClipboard';
import { keyHint } from '../lib/shortcuts';
import { useEscapeToClose } from '../../../lib/useEscapeToClose';

/** A key hint at the right of a menu item, as the other map menus show them. */
const Hint = ({ k }: { k: string }) => <span className="shrink-0 text-[10px] text-white/35">{k}</span>;

const COPY_ITEMS: { kind: DeviceAttributeKind; label: string; title: string }[] = [
    { kind: 'icon', label: 'Copy icon', title: 'The icon and its colour (or the automatic icon)' },
    { kind: 'location', label: 'Copy location', title: 'Where it sits on the geo map' },
    { kind: 'poll', label: 'Copy poll method', title: 'The poll method and its credential' },
    { kind: 'parent', label: 'Copy parent', title: 'The uplink parent (or no parent)' },
];

/** What a paste will put on the targets, for the Paste item's tooltip. */
function clipDetail(clip: DeviceAttributeClip): string {
    if (clip.kind === 'parent') {
        return clip.parent_device_id === null ? 'No parent (pasting clears the parent)' : `Parent: ${clip.parent_name ?? `device #${clip.parent_device_id}`}`;
    }
    return '';
}

/** Where a right-click opened the menu, and on which device. The device itself is looked up
 *  live by id at render, so the menu can't outlive (or misreport) the thing it acts on. */
export type NodeMenuState = {
    deviceId: number;
    x: number;
    y: number;
    /** Every selected device card, when the right-clicked one is part of a multi-selection (2+). */
    selectionIds?: number[];
};

const MARGIN = 8; // keep the menu clear of the viewport edges

/**
 * Right-click menu for a device card on the map (GitHub #45).
 *
 * Open device page (O; Shift, Ctrl or Cmd for a new tab) is for everyone, so every device has a
 * menu. Edit (E) is a write: the caller leaves onEdit out for a non-admin.
 *
 * Tools (when the device has a management IP, for every operator - the same as the inspector's
 * buttons, plus HTTP/HTTPS): open it in Winbox, SSH or a browser, trace the path to it, or (admin,
 * RouterOS) upgrade it.
 *
 * Everything else is management, admin-only (every item is a write, and non-admin operators are
 * read-only app-wide, FR-38): its place in the hierarchy, taking it off this map, or deleting it -
 * the reversible action and the destructive one clearly separated; delete goes through a
 * confirmation that counts what it takes with it.
 *
 * Copy attribute: put this device's icon, location, poll method or parent on the attribute
 * clipboard; Paste then applies it to the right-clicked device, or to every selected one, until
 * Clear copied ... empties the clipboard.
 *
 * New device from this: opens Add device pre-filled with this device's settings, so a sibling
 * only needs its own name and management IP.
 *
 * Add to another map: puts this device - or the whole selection - on a second map as well.
 * Remove from this map works on the whole selection too (after a confirmation).
 */
export function MapNodeMenu({
    device,
    x,
    y,
    isAdmin,
    onThisMap,
    onOpen,
    onEdit,
    onTrace,
    onUpgrade,
    onSetParent,
    onClearParent,
    onRemoveFromMap,
    onDelete,
    onClose,
    selectionCount = 0,
    onBulkEdit,
    onCopyAttribute,
    clip = null,
    onPasteAttribute,
    onClearAttribute,
    onCloneDevice,
    onAddToMap,
}: {
    device: Device;
    x: number;
    y: number;
    isAdmin: boolean;
    onThisMap: boolean;
    /** Open the device page; `newTab` with Shift / Ctrl / Cmd held. */
    onOpen?: (newTab: boolean) => void;
    /** Edit this device (one device; a multi-selection gets onBulkEdit instead). */
    onEdit?: () => void;
    onTrace: () => void;
    onUpgrade: () => void;
    onSetParent?: () => void;
    onClearParent?: () => void;
    onRemoveFromMap?: () => void;
    onDelete?: () => void;
    onClose: () => void;
    /** How many device cards are selected along with this one; 2+ offers the bulk edit. */
    selectionCount?: number;
    onBulkEdit?: () => void;
    onCopyAttribute?: (kind: DeviceAttributeKind) => void;
    /** What's on the attribute clipboard, offered as a paste onto the selection (or this device). */
    clip?: DeviceAttributeClip | null;
    onPasteAttribute?: () => void;
    /** Empty the attribute clipboard, so a later paste can't happen by accident. */
    onClearAttribute?: () => void;
    /** Open Add device pre-filled from this device. */
    onCloneDevice?: () => void;
    /** Pick another map to put this device (or the selection) on as well. */
    onAddToMap?: () => void;
}) {
    const ref = useRef<HTMLDivElement>(null);
    const [pos, setPos] = useState({ x, y });
    const [copyOpen, setCopyOpen] = useState(false);
    // The Copy attribute flyout opens to the right, or to the left when there's no room for it.
    const flyLeft = pos.x + 2 * 240 + MARGIN > window.innerWidth;

    // Flip/clamp into view once measured - a right-click near the bottom-right of the canvas
    // would otherwise open the menu half off-screen.
    useLayoutEffect(() => {
        const box = ref.current?.getBoundingClientRect();
        if (!box) return;
        setPos({
            x: Math.max(MARGIN, Math.min(x, window.innerWidth - box.width - MARGIN)),
            y: Math.max(MARGIN, Math.min(y, window.innerHeight - box.height - MARGIN)),
        });
    }, [x, y]);

    useEscapeToClose(onClose);

    const item =
        'flex w-full items-center gap-2.5 rounded-xl px-2.5 py-1.5 text-left text-xs transition-colors duration-200 ease-fluid hover:bg-white/10';

    // The tools sit in a compact grid, like the inspector's action buttons.
    const tool =
        'flex items-center justify-center gap-1 rounded-lg px-1.5 py-1.5 text-[11px] text-white/75 ring-1 ring-white/10 transition-colors duration-200 ease-fluid hover:bg-white/10 disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent';

    const run = (action: () => void) => () => {
        onClose();
        action();
    };

    const ip = device.mgmt_ip;
    const upgrading = !!device.upgrade_status && UPGRADE_IN_PROGRESS.has(device.upgrade_status);
    const isRouterOs = device.poll_method === 'routeros';

    // A link out: closes the menu and lets the browser follow it. Web pages open in a new tab;
    // winbox:// and ssh:// hand off to the local app, so they stay in this one (as in the inspector).
    const linkOut = (href: string, label: string, icon: ReactNode, title: string, newTab = false) => (
        <a
            href={href}
            onClick={onClose}
            title={title}
            target={newTab ? '_blank' : undefined}
            rel={newTab ? 'noopener noreferrer' : undefined}
            className={tool}
        >
            {icon}
            {label}
        </a>
    );

    // Portalled to <body> so the click coordinates stay viewport-relative whatever the canvas
    // has been panned/zoomed to, and so it paints over the map furniture.
    return createPortal(
        <>
            {/* Click-away - any outside click (either button) dismisses. */}
            <div className="fixed inset-0 z-40" onClick={onClose} onContextMenu={(e) => { e.preventDefault(); onClose(); }} />
            <div
                ref={ref}
                style={{ left: pos.x, top: pos.y }}
                className="animate-rise fixed z-50 w-60 rounded-2xl bg-surface/95 p-1.5 shadow-[0_20px_60px_-15px_rgba(0,0,0,0.9)] ring-1 ring-white/10 backdrop-blur-xl"
            >
                <div className="flex items-center gap-2 px-2.5 pb-1.5 pt-1">
                    <StatusDot status={device.status} />
                    <span className="min-w-0 flex-1 truncate text-xs font-semibold text-white/90">{device.name}</span>
                </div>
                <p className="truncate px-2.5 pb-1.5 text-[10px] text-white/35">
                    {ip ? `${ip} · ` : ''}
                    {device.parent_name ? `Under ${device.parent_name}` : 'No parent'}
                </p>

                {ip && (
                    <>
                        <div className="my-1 h-px bg-white/10" />
                        <p className="px-2.5 pb-1 pt-0.5 text-[10px] font-semibold uppercase tracking-wider text-white/35">Tools</p>
                        <div className="grid grid-cols-3 gap-1 px-1 pb-1">
                            {linkOut(winboxUrl(ip), 'Winbox', <AppWindow weight="light" className="h-3.5 w-3.5" />, `Open ${ip} in Winbox`)}
                            {linkOut(sshUrl(ip), 'SSH', <Terminal weight="light" className="h-3.5 w-3.5" />, `SSH to ${ip}`)}
                            <button type="button" onClick={run(onTrace)} title="Live hop-by-hop trace from this server to the device (MTR)" className={tool}>
                                <Path weight="light" className="h-3.5 w-3.5" />
                                Trace
                            </button>
                            {linkOut(httpUrl(ip), 'HTTP', <Globe weight="light" className="h-3.5 w-3.5" />, `Open http://${ip} in a new tab`, true)}
                            {linkOut(httpsUrl(ip), 'HTTPS', <LockSimple weight="light" className="h-3.5 w-3.5" />, `Open https://${ip} in a new tab`, true)}
                            {isAdmin && (
                                <button
                                    type="button"
                                    onClick={run(onUpgrade)}
                                    disabled={!isRouterOs || upgrading}
                                    title={!isRouterOs ? 'RouterOS devices only' : upgrading ? device.upgrade_message ?? 'Upgrade in progress' : 'Download latest RouterOS + reboot'}
                                    className={tool}
                                >
                                    {upgrading ? <CircleNotch weight="bold" className="h-3.5 w-3.5 animate-spin" /> : <ArrowCircleUp weight="light" className="h-3.5 w-3.5" />}
                                    Upgrade
                                </button>
                            )}
                        </div>
                        <div className="my-1 h-px bg-white/10" />
                    </>
                )}

                {onOpen && (
                    <button
                        onClick={(e) => {
                            onClose();
                            onOpen(e.shiftKey || e.ctrlKey || e.metaKey);
                        }}
                        onAuxClick={(e) => {
                            if (e.button !== 1) return; // middle-click: a new tab, as for a link
                            onClose();
                            onOpen(true);
                        }}
                        title="The full device page: graphs, ports, events (Shift+O or a Ctrl-click for a new tab)"
                        className={`${item} text-white/75`}
                    >
                        <ArrowSquareOut weight="light" className="h-4 w-4 shrink-0 text-sky-300" />
                        <span className="flex-1">Open device page</span>
                        <Hint k={keyHint('open')} />
                    </button>
                )}
                {isAdmin && selectionCount < 2 && onEdit && (
                    <button onClick={run(onEdit)} className={`${item} text-white/75`}>
                        <PencilSimple weight="light" className="h-4 w-4 shrink-0 text-amber-300" />
                        <span className="flex-1">Edit device...</span>
                        <Hint k={keyHint('edit')} />
                    </button>
                )}
                {isAdmin && selectionCount >= 2 && onBulkEdit && (
                    <button onClick={run(onBulkEdit)} title="Change the same settings on every selected device" className={`${item} text-white/75`}>
                        <PencilSimple weight="light" className="h-4 w-4 shrink-0 text-emerald-300" />
                        <span className="flex-1">Edit {selectionCount} selected devices...</span>
                        <Hint k={keyHint('edit')} />
                    </button>
                )}

                {isAdmin && (
                    <>
                        {onCloneDevice && (
                            <>
                                <button onClick={run(onCloneDevice)} title="Add a new device with this one's settings - then change its name and management IP" className={`${item} text-white/75`}>
                                    <CopySimple weight="light" className="h-4 w-4 shrink-0 text-emerald-300" />
                                    <span className="flex-1">New device from this...</span>
                                </button>
                                <div className="my-1 h-px bg-white/10" />
                            </>
                        )}

                        {(() => {
                            const pasteCount = selectionCount >= 2 ? selectionCount : 1;
                            // Pasting a device's attribute back onto itself alone does nothing.
                            const canPaste = clip && onPasteAttribute && (selectionCount >= 2 || clip.fromId !== device.id);
                            const canClear = clip && onClearAttribute;
                            if (!onCopyAttribute && !canPaste && !canClear) return null;
                            return (
                                <>
                                    {canClear && (
                                        <button
                                            onClick={run(onClearAttribute)}
                                            title={`Forget the ${ATTRIBUTE_LABEL[clip.kind]} copied from ${clip.fromName}, so it can't be pasted by accident`}
                                            className={`${item} text-white/75`}
                                        >
                                            <Eraser weight="light" className="h-4 w-4 shrink-0 text-emerald-300" />
                                            <span className="flex-1">Clear copied {ATTRIBUTE_LABEL[clip.kind]}</span>
                                        </button>
                                    )}
                                    {onCopyAttribute && (
                                        <div className="relative" onMouseEnter={() => setCopyOpen(true)} onMouseLeave={() => setCopyOpen(false)}>
                                            <button
                                                type="button"
                                                onClick={() => setCopyOpen((o) => !o)}
                                                aria-expanded={copyOpen}
                                                className={`${item} text-white/75 ${copyOpen ? 'bg-white/10' : ''}`}
                                            >
                                                <Copy weight="light" className="h-4 w-4 shrink-0 text-emerald-300" />
                                                <span className="flex-1">Copy attribute</span>
                                                <CaretRight weight="bold" className="h-3 w-3 shrink-0 text-white/40" />
                                            </button>
                                            {copyOpen && (
                                                // Padding, not margin, on the outer box so the pointer can cross the gap.
                                                <div className={`absolute top-0 z-10 ${flyLeft ? 'right-full pr-1.5' : 'left-full pl-1.5'}`}>
                                                    <div className="w-48 rounded-2xl bg-surface/95 p-1.5 shadow-[0_20px_60px_-15px_rgba(0,0,0,0.9)] ring-1 ring-white/10 backdrop-blur-xl">
                                                        {COPY_ITEMS.map((c) => {
                                                            const none = attributeOf(device, c.kind) === null;
                                                            return (
                                                                <button
                                                                    key={c.kind}
                                                                    type="button"
                                                                    disabled={none}
                                                                    onClick={run(() => onCopyAttribute(c.kind))}
                                                                    title={none ? 'This device has no location to copy' : c.title}
                                                                    className={`${item} text-white/75 disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent`}
                                                                >
                                                                    <span className="flex-1">{c.label}</span>
                                                                </button>
                                                            );
                                                        })}
                                                    </div>
                                                </div>
                                            )}
                                        </div>
                                    )}
                                    {canPaste && (
                                        <button
                                            onClick={run(onPasteAttribute)}
                                            title={[`Copied from ${clip.fromName}`, clipDetail(clip)].filter(Boolean).join('. ')}
                                            className={`${item} text-white/75`}
                                        >
                                            <ClipboardText weight="light" className="h-4 w-4 shrink-0 text-emerald-300" />
                                            <span className="flex-1">
                                                Paste {ATTRIBUTE_LABEL[clip.kind]} to {selectionCount >= 2 ? `${pasteCount} selected devices` : 'this device'}
                                            </span>
                                        </button>
                                    )}
                                </>
                            );
                        })()}

                        {onSetParent && (
                            <>
                                {/* Nothing above drew a line (history playback leaves out Clone and Copy). */}
                                {!onCloneDevice && !onCopyAttribute && <div className="my-1 h-px bg-white/10" />}
                                <button onClick={run(onSetParent)} className={`${item} text-white/75`}>
                                    <TreeStructure weight="light" className="h-4 w-4 shrink-0 text-emerald-300" />
                                    <span className="flex-1">{device.parent_device_id === null ? 'Set parent...' : 'Change parent...'}</span>
                                </button>
                                {device.parent_device_id !== null && onClearParent && (
                                    <button onClick={run(onClearParent)} className={`${item} text-white/75`}>
                                        <LinkBreak weight="light" className="h-4 w-4 shrink-0 text-white/40" />
                                        <span className="flex-1">Clear parent</span>
                                    </button>
                                )}
                                <div className="my-1 h-px bg-white/10" />
                            </>
                        )}

                        {onAddToMap && (
                            <button
                                onClick={run(onAddToMap)}
                                title="Also show it on another map - it stays on this one"
                                className={`${item} text-white/75`}
                            >
                                <MapTrifold weight="light" className="h-4 w-4 shrink-0 text-indigo-300" />
                                <span className="flex-1">{selectionCount >= 2 ? `Add ${selectionCount} devices to another map...` : 'Add to another map...'}</span>
                            </button>
                        )}
                        {onThisMap && onRemoveFromMap && (
                            <button
                                onClick={run(onRemoveFromMap)}
                                title="Takes it off this map only - it stays monitored, and keeps its links and history"
                                className={`${item} text-white/75`}
                            >
                                <EyeSlash weight="light" className="h-4 w-4 shrink-0 text-white/40" />
                                <span className="flex-1">{selectionCount >= 2 ? `Remove ${selectionCount} devices from this map...` : 'Remove from this map'}</span>
                                <Hint k={keyHint('remove')} />
                            </button>
                        )}
                        {onDelete && (
                            <>
                                <div className="my-1 h-px bg-white/10" />
                                <button
                                    onClick={run(onDelete)}
                                    title="Deletes the device everywhere - monitoring, links and history included"
                                    className={`${item} text-rose-300/90 hover:bg-rose-500/10`}
                                >
                                    <TrashSimple weight="light" className="h-4 w-4 shrink-0" />
                                    <span className="flex-1">{selectionCount >= 2 ? `Delete ${selectionCount} devices...` : 'Delete device...'}</span>
                                    <Hint k={keyHint('delete')} />
                                </button>
                            </>
                        )}
                    </>
                )}
            </div>
        </>,
        document.body,
    );
}
