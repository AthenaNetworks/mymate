import { useCallback, useMemo, useRef, useState } from 'react';
import { ReactFlowProvider, useReactFlow } from '@xyflow/react';
import { ArrowSquareOut, ClockCounterClockwise, EyeSlash, PencilSimple, TrashSimple } from '@phosphor-icons/react';
import { GeoFlow, type GeoNoteHandlers } from './GeoFlow';
import { LinkBinderDialog, type PendingLink } from '../../topology/components/LinkBinderDialog';
import { MapSwitcher } from '../../maps/components/MapSwitcher';
import { useMapDevices } from '../../devices/api/getDevices';
import { useMapLinks } from '../../topology/api/getLinks';
import { useUpdateDevice } from '../../devices/api/updateDevice';
import { useIsAdmin } from '../../auth/api/auth';
import { useCreateMapNote, useDeleteMapNote, useMap, useUpdateMapNote } from '../../maps/api/maps';
import { useMapChannel } from '../../topology/hooks/useMapChannel';
import { useMapConfig } from '../api/geo';
import { usePlayback } from '../hooks/usePlayback';
import { PlaybackBadge, PlaybackBar } from './PlaybackBar';
import { selectDevice, setInspectorOpen, useActiveMapId, useSelectedDeviceId } from '../../../lib/shellStore';
import { CanvasMenu, type CanvasMenuItem } from '../../topology/components/CanvasMenu';
import { DeleteSelectionDialog, type DeletePlan } from '../../topology/components/DeleteSelectionDialog';
import { DeleteDeviceDialog } from '../../topology/components/DeleteDeviceDialog';
import { LinkHistoryDialog } from '../../topology/components/LinkHistoryDialog';
import { DeviceDialog } from '../../devices/components/DeviceDialog';
import { BulkEditDevicesDialog } from '../../devices/components/BulkEditDevicesDialog';
import { keyHint, useMapKeys } from '../../topology/lib/shortcuts';
import { isUncovered } from '../../topology/lib/keyboard';
import { openDevice, readSelection, soleItem } from '../../topology/lib/mapSelection';

type Menu = { kind: 'device' | 'note' | 'link'; id: number; x: number; y: number; selectionIds?: number[] };

function GeoFlowInner() {
    const activeMapId = useActiveMapId();
    const isAdmin = useIsAdmin();
    const { data: config } = useMapConfig();
    const { data: mapDetail } = useMap(activeMapId);
    const { data: devices } = useMapDevices(activeMapId); // this map's devices only (GitHub #22)
    const { data: links } = useMapLinks(activeMapId);
    const update = useUpdateDevice();
    const selectedDeviceId = useSelectedDeviceId();
    useMapChannel();

    const memberIds = useMemo(() => new Set((mapDetail?.positions ?? []).map((p) => p.device_id)), [mapDetail]);
    // History playback (GitHub #22): while it's on, the canvas draws the frame instead of live data.
    const pb = usePlayback(activeMapId, devices, links);
    const nameById = useMemo(() => new Map((devices ?? []).map((d) => [d.id, d.name])), [devices]);

    // Editing on the geo map (GitHub #52): admins only, and never while looking at history.
    const editable = isAdmin && !pb.active && activeMapId !== null;
    const [pending, setPending] = useState<PendingLink | null>(null);
    const createNote = useCreateMapNote();
    const updateNote = useUpdateMapNote();
    const deleteNote = useDeleteMapNote();
    const noteHandlers = useMemo<GeoNoteHandlers | undefined>(() => {
        if (!editable || activeMapId === null) return undefined;
        const mapId = activeMapId;
        return {
            onAdd: (latitude, longitude) => createNote.mutate({ mapId, text: 'New label', latitude, longitude }),
            onMove: (noteId, latitude, longitude) => updateNote.mutate({ mapId, noteId, latitude, longitude }),
            onSave: (noteId, text) => updateNote.mutate({ mapId, noteId, text }),
            onStyle: (noteId, patch) => updateNote.mutate({ mapId, noteId, ...patch }),
            onRemove: (noteId) => deleteNote.mutate({ mapId, noteId }),
        };
        // The mutation objects change identity every render; their mutate is stable enough here.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [editable, activeMapId]);
    // Open / edit / delete, from the keyboard (lib/shortcuts) and right-click menus - the same
    // as on the diagram, for what geographic mode shows: devices, labels and links.
    const { getNodes, getEdges, setNodes, setEdges } = useReactFlow();
    const wrapRef = useRef<HTMLDivElement>(null);
    const [menu, setMenu] = useState<Menu | null>(null);
    const [editDeviceId, setEditDeviceId] = useState<number | null>(null);
    const [bulkEditIds, setBulkEditIds] = useState<number[] | null>(null);
    const [deleteDeviceId, setDeleteDeviceId] = useState<number | null>(null);
    const [history, setHistory] = useState<{ id: number; tab: 'history' | 'edit' } | null>(null);
    const [deletePlan, setDeletePlan] = useState<DeletePlan | null>(null);
    const [noteEdit, setNoteEdit] = useState<{ noteId: number; at: number } | null>(null);

    // Backspace takes devices off this map, Delete deletes them everywhere; labels and links are
    // deleted by either. One device deleted gets the device's own dialog; the rest one dialog.
    const planDelete = useCallback(
        (mode: 'remove' | 'delete', deviceIds: number[], noteIds: number[] = [], linkIds: number[] = []) => {
            if (activeMapId === null) return;
            if (mode === 'delete' && deviceIds.length === 1 && noteIds.length + linkIds.length === 0) return setDeleteDeviceId(deviceIds[0]);
            const on = new Set(deviceIds);
            // Links on this map with an end on a selected device (a stack hides which card a link
            // meets, so read them from the data rather than the drawn edges).
            const touching = (links ?? [])
                .filter((l) => memberIds.has(l.a_device_id) && memberIds.has(l.b_device_id) && (on.has(l.a_device_id) || on.has(l.b_device_id)))
                .map((l) => l.id);
            setDeletePlan({
                mapId: activeMapId,
                mode,
                devices: deviceIds.map((id) => ({ id, name: nameById.get(id) ?? `device ${id}` })),
                notes: noteIds,
                links: linkIds.filter((id) => !touching.includes(id)),
                mapLinks: [],
                attachedLinks: touching,
            });
        },
        [activeMapId, links, memberIds, nameById],
    );

    useMapKeys((e) => {
        const key = e.key;
        if (!['o', 'O', 'e', 'Backspace', 'Delete', 'Escape'].includes(key)) return false;
        if (!isUncovered(wrapRef.current)) return false;
        const nds = getNodes();
        const eds = getEdges();
        const sel = readSelection(nds, eds);
        if (key === 'Escape') {
            if (!nds.some((n) => n.selected) && !eds.some((x) => x.selected) && selectedDeviceId === null) return false;
            setNodes((all) => all.map((n) => (n.selected ? { ...n, selected: false } : n)));
            setEdges((all) => all.map((x) => (x.selected ? { ...x, selected: false } : x)));
            selectDevice(null);
            setInspectorOpen(false);
            return true;
        }
        if (key === 'Backspace' || key === 'Delete') {
            if (!editable || sel.devices.length + sel.notes.length + sel.links.length === 0) return false;
            planDelete(key === 'Delete' ? 'delete' : 'remove', sel.devices, sel.notes, sel.links);
            return true;
        }
        if (key === 'o' || key === 'O') {
            const one = soleItem(sel);
            if (one?.kind === 'devices') openDevice(one.id, e.shiftKey);
            else if (one?.kind === 'links') setHistory({ id: one.id, tab: 'history' });
            else return false;
            return true;
        }
        if (!editable) return false;
        const total = sel.devices.length + sel.notes.length + sel.links.length;
        if (sel.devices.length >= 2 && sel.devices.length === total) {
            setBulkEditIds(sel.devices);
            return true;
        }
        const one = soleItem(sel);
        if (one?.kind === 'devices') setEditDeviceId(one.id);
        else if (one?.kind === 'notes') setNoteEdit({ noteId: one.id, at: Date.now() });
        else if (one?.kind === 'links') setHistory({ id: one.id, tab: 'edit' });
        else return false;
        return true;
    });

    const unplaced = useMemo(
        () => (devices ?? []).filter((d) => memberIds.has(d.id) && (d.geo_latitude == null || d.geo_longitude == null)),
        [devices, memberIds],
    );

    if (config && !config.enabled) {
        return <div className="grid h-full place-items-center text-sm text-white/50">Geo mode needs a tile URL (MYMATE_MAP_TILE_URL) set.</div>;
    }

    const menuItems = (m: Menu): CanvasMenuItem[] => {
        const ids = m.selectionIds ?? [m.id];
        if (m.kind === 'device') {
            return [
                { key: 'open', label: 'Open device page', icon: <ArrowSquareOut weight="light" className="h-4 w-4 text-sky-300" />, shortcut: keyHint('open'), onSelect: () => openDevice(m.id) },
                ...(editable
                    ? [
                          ids.length >= 2
                              ? { key: 'edit', label: `Edit ${ids.length} selected devices...`, icon: <PencilSimple weight="light" className="h-4 w-4 text-emerald-300" />, shortcut: keyHint('edit'), onSelect: () => setBulkEditIds(ids) }
                              : { key: 'edit', label: 'Edit device...', icon: <PencilSimple weight="light" className="h-4 w-4 text-amber-300" />, shortcut: keyHint('edit'), onSelect: () => setEditDeviceId(m.id) },
                          'divider' as const,
                          { key: 'remove', label: ids.length >= 2 ? `Remove ${ids.length} devices from this map...` : 'Remove from this map...', icon: <EyeSlash weight="light" className="h-4 w-4 text-white/40" />, shortcut: keyHint('remove'), onSelect: () => planDelete('remove', ids) },
                          { key: 'delete', label: ids.length >= 2 ? `Delete ${ids.length} devices...` : 'Delete device...', icon: <TrashSimple weight="light" className="h-4 w-4" />, danger: true, shortcut: keyHint('delete'), onSelect: () => planDelete('delete', ids) },
                      ]
                    : []),
            ];
        }
        if (m.kind === 'note') {
            return [
                { key: 'edit', label: 'Edit', icon: <PencilSimple weight="light" className="h-4 w-4 text-amber-300" />, shortcut: keyHint('edit'), onSelect: () => setNoteEdit({ noteId: m.id, at: Date.now() }) },
                'divider',
                { key: 'delete', label: 'Delete label', icon: <TrashSimple weight="light" className="h-4 w-4" />, danger: true, shortcut: keyHint('delete'), onSelect: () => planDelete('remove', [], [m.id]) },
            ];
        }
        return [
            { key: 'open', label: 'Link history', icon: <ClockCounterClockwise weight="light" className="h-4 w-4 text-sky-300" />, shortcut: keyHint('open'), onSelect: () => setHistory({ id: m.id, tab: 'history' }) },
            ...(editable
                ? [
                      { key: 'edit', label: 'Edit link...', icon: <PencilSimple weight="light" className="h-4 w-4 text-amber-300" />, shortcut: keyHint('edit'), onSelect: () => setHistory({ id: m.id, tab: 'edit' }) },
                      'divider' as const,
                      { key: 'delete', label: 'Delete link...', icon: <TrashSimple weight="light" className="h-4 w-4" />, danger: true, shortcut: keyHint('delete'), onSelect: () => planDelete('remove', [], [], [m.id]) },
                  ]
                : []),
        ];
    };
    const menuHeading = (m: Menu): string => {
        if (m.kind === 'device') return m.selectionIds ? `${m.selectionIds.length} devices` : (nameById.get(m.id) ?? 'Device');
        if (m.kind === 'note') return 'Label';
        const l = (links ?? []).find((x) => x.id === m.id);
        return l ? `${nameById.get(l.a_device_id) ?? 'device'} ⟷ ${nameById.get(l.b_device_id) ?? 'device'}` : 'Link';
    };

    return (
        <div ref={wrapRef} className="relative h-full">
            <GeoFlow
                devices={pb.view.devices}
                links={pb.view.links}
                memberIds={memberIds}
                tileUrl={config?.enabled ? config.tile_url : null}
                attribution={config?.attribution}
                tiles={config?.tiles}
                // The map settings button sits bottom right, where the playback bar goes.
                tilesControl={!pb.active}
                fitKey={activeMapId}
                selectedDeviceId={selectedDeviceId}
                onDeviceClick={selectDevice}
                // Moving a pin is a write, so only an admin gets to drag (the API refuses anyone
                // else), and not while looking at history.
                onDevicesMoved={isAdmin && !pb.active ? (moves) => moves.forEach((m) => update.mutate({ id: m.id, latitude: m.lat, longitude: m.lng })) : undefined}
                emptyHint={editable ? 'Use "not pinned" at the bottom left to drop devices on the map, or set a location in the device editor.' : 'Set a location on a device (its editor), then it shows here.'}
                notes={mapDetail?.map_notes}
                noteHandlers={noteHandlers}
                onConnectDevices={editable ? ({ a, b, aHandle, bHandle }) => setPending({ aDeviceId: a, bDeviceId: b, aHandle, bHandle }) : undefined}
                unplaced={editable ? unplaced : undefined}
                onPlaceDevice={editable ? (id, latitude, longitude) => update.mutate({ id, latitude, longitude }) : undefined}
                // Right-click: a device (everyone: Open; admins: edit, remove, delete), a label
                // (admins: edit, delete), a link (everyone: history; admins: edit, delete).
                onNodeMenu={(e, node) => {
                    if (node.type === 'device') {
                        e.preventDefault();
                        const id = Number(node.id);
                        const chosen = getNodes().filter((n) => n.type === 'device' && n.selected).map((n) => Number(n.id));
                        // Inside a multi-selection: act on all of it; otherwise this card becomes the selection.
                        if (!(node.selected && chosen.length >= 2)) selectDevice(id);
                        setMenu({ kind: 'device', id, x: e.clientX, y: e.clientY, selectionIds: node.selected && chosen.length >= 2 ? chosen : undefined });
                    } else if (node.type === 'note' && editable) {
                        // Text being edited keeps the browser's menu (spelling, paste).
                        const t = e.target as HTMLElement;
                        if (t.isContentEditable || t.tagName === 'TEXTAREA' || t.tagName === 'INPUT') return;
                        e.preventDefault();
                        setMenu({ kind: 'note', id: Number(node.id.slice('note:'.length)), x: e.clientX, y: e.clientY });
                    }
                }}
                onEdgeMenu={(e, edge) => {
                    if (edge.type !== 'util') return;
                    e.preventDefault();
                    setMenu({ kind: 'link', id: Number(edge.id), x: e.clientX, y: e.clientY });
                }}
                noteEditRequest={noteEdit}
                topLeft={
                    <>
                        <MapSwitcher />
                        <PlaybackBadge pb={pb} />
                    </>
                }
            />
            {pb.active && <PlaybackBar pb={pb} deviceName={(id) => nameById.get(id) ?? `device ${id}`} />}
            {pending && devices && <LinkBinderDialog pending={pending} devices={devices} onClose={() => setPending(null)} />}
            {menu && <CanvasMenu x={menu.x} y={menu.y} heading={menuHeading(menu)} items={menuItems(menu)} onClose={() => setMenu(null)} />}
            {editDeviceId !== null && devices?.some((d) => d.id === editDeviceId) && (
                <DeviceDialog mode="edit" device={devices.find((d) => d.id === editDeviceId)!} onClose={() => setEditDeviceId(null)} />
            )}
            {bulkEditIds !== null && <BulkEditDevicesDialog deviceIds={bulkEditIds} onClose={() => setBulkEditIds(null)} />}
            {deleteDeviceId !== null && devices?.some((d) => d.id === deleteDeviceId) && (
                <DeleteDeviceDialog device={devices.find((d) => d.id === deleteDeviceId)!} onClose={() => setDeleteDeviceId(null)} />
            )}
            {history !== null && devices && links?.some((l) => l.id === history.id) && (
                <LinkHistoryDialog
                    key={`${history.id}-${history.tab}`}
                    link={links.find((l) => l.id === history.id)!}
                    devices={devices}
                    defaultTab={history.tab}
                    onClose={() => setHistory(null)}
                />
            )}
            {deletePlan !== null && <DeleteSelectionDialog plan={deletePlan} onClose={() => setDeletePlan(null)} />}
        </div>
    );
}

/**
 * Geographic mode for a map (GitHub #11): the map's live devices and links fed into GeoFlow, the
 * shared geo canvas the public wallboard draws with too.
 */
export function GeoFlowCanvas() {
    return (
        <ReactFlowProvider>
            <GeoFlowInner />
        </ReactFlowProvider>
    );
}
