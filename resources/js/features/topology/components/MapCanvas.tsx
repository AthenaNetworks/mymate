import { displayName } from '../../../lib/deviceName';
import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import {
    ReactFlow,
    Background,
    BackgroundVariant,
    ConnectionMode,
    MiniMap,
    useNodesState,
    useEdgesState,
    useReactFlow,
    ViewportPortal,
    type Node,
    type Edge,
    type Connection,
} from '@xyflow/react';
import '@xyflow/react/dist/style.css';
import { AlignBottom, AlignCenterHorizontal, AlignCenterVertical, AlignLeft, AlignRight, AlignTop, ArrowCounterClockwise, ArrowSquareOut, ArrowsOutCardinal, ClockCounterClockwise, CaretDown, CircleDashed, ClipboardText, Columns, Copy, CopySimple, Cube, DoorOpen, DotsNine, DotsThreeVertical, EyeSlash, Globe, Graph, GridFour, ImageSquare, Info, LineSegment, LinkBreak, MagnetStraight, Note, PencilSimple, Plus, PushPin, Rows, Sparkle, TrashSimple, TreeStructure, WaveSine } from '@phosphor-icons/react';
import { DeviceDialog, cloneDefaults, type DeviceDialogDefaults } from '../../devices/components/DeviceDialog';
import { useContrast, useTheme } from '../../../lib/theme';
import { DeviceNode } from '../nodes/DeviceNode';
import { MapPortalNode } from '../nodes/MapPortalNode';
import { ChildMapNode } from '../nodes/ChildMapNode';
import { MapNoteNode, type MapNoteStylePatch } from '../nodes/MapNoteNode';
import { MapImageNode } from '../nodes/MapImageNode';
import { ImageLibraryDialog } from '../../maps/components/ImageLibraryDialog';
import { useCreateMapImage, useDeleteMapImage, useUpdateMapImage } from '../../maps/api/imageAssets';
import { UtilEdge, type UtilEdgeData } from '../edges/UtilEdge';
import { MapLinkEdge } from '../edges/MapLinkEdge';
import { ChildLinkEdge } from '../edges/ChildLinkEdge';
import { LinkBinderDialog, type PendingLink } from './LinkBinderDialog';
import { LinkTooltip, endOf, type LinkHover, type LinkLive } from './LinkTooltip';
import { LinkHistoryDialog } from './LinkHistoryDialog';
import { AddChildMapDialog } from './AddChildMapDialog';
import { MapLinkEditor } from './MapLinkEditor';
import { MapSwitcher } from '../../maps/components/MapSwitcher';
import { MapBreadcrumb } from '../../maps/components/MapBreadcrumb';
import { MapSearch } from './MapSearch';
import { MapNodeMenu, type NodeMenuState } from './MapNodeMenu';
import { BulkEditDevicesDialog } from '../../devices/components/BulkEditDevicesDialog';
import { TraceModal } from './TraceModal';
import { useUpgradeDevices } from '../../devices/api/upgradeDevices';
import { AddToMapDialog } from './AddToMapDialog';
import { MapPortalMenu, type PortalMenuState } from './MapPortalMenu';
import { CanvasMenu } from './CanvasMenu';
import { shortcut, useNoteClipboard } from '../hooks/useNoteClipboard';
import { SetParentDialog } from './SetParentDialog';
import { DeleteDeviceDialog } from './DeleteDeviceDialog';
import { MapControls } from './MapControls';
import { DeleteSelectionDialog, type DeletePlan } from './DeleteSelectionDialog';
import { keyHint, useMapKeys } from '../lib/shortcuts';
import { isUncovered } from '../lib/keyboard';
import { linksTouching, openDevice, openMap, readSelection, soleItem } from '../lib/mapSelection';
import { MapBackground } from './MapBackground';
import { OspfCostControl } from './OspfCostControl';
import { GridArrangeDialog, type GridArrangeChoice } from './GridArrangeDialog';
import { ConfirmDialog } from '../../../components/Dialog';
import { useMap, useSaveMapPositions, isEmptyBatch, type MapPositionBatch, useAddDeviceToMap, useRemoveDeviceFromMap, useRemoveDevicesFromMap, useCreateMapLink, useUpdateMapLink, useDeleteMapLink, useRemoveChildMap, useCreateMapNote, useUpdateMapNote, useResetPortalPosition } from '../../maps/api/maps';
import { useMapChannel } from '../hooks/useMapChannel';
import { useMapCanvasPlayback } from '../hooks/useMapCanvasPlayback';
import { PlaybackBadge, PlaybackBar } from '../../geo/components/PlaybackBar';
import { useIsAdmin } from '../../auth/api/auth';
import { useMapDevices } from '../../devices/api/getDevices';
import { useUpdateDevice } from '../../devices/api/updateDevice';
import { useMapLinks } from '../api/getLinks';
import { useFaceSensors } from '../../settings/api/sensors';
import { useDeleteLink } from '../api/deleteLink';
import { useUpdateLink } from '../api/updateLink';
import { computeLayout, dependencyLayout, declump, type LayoutKind } from '../lib/layout';
import { alignBoxes, ALIGN_LABEL, ALIGN_MIN, type AlignKind } from '../lib/align';
import { flashPlacedDevice } from '../lib/mapToolsSession';
import { gridPositions, nearestSnapPoint, sortCards, type GridCard } from '../lib/gridArrange';
import { useCaptureLayoutSnapshot, useUndoLayout, useLayoutSnapshotCount } from '../api/layoutSnapshots';
import { bundleParallel, computeData, linkUtil, metaOf, type EdgeMeta, type UtilMap } from '../lib/edgeData';
import { PORTALS_TOGGLE_ALLOWED, setPortalsShown, usePortalsShown } from '../lib/portalVisibility';
import { selectDevice, setActiveMap, setEdgeAttach, setEdgeStyle, setInspectorOpen, setLayoutKind, setMapGrid, useActiveMapId, useEdgeAttach, useEdgeStyle, useLayoutKind, useMapGrid, useMapGridColor, useMapGridSize, useSelectedDeviceId } from '../../../lib/shellStore';
import { pushToast } from '../../../lib/toast';
import { clearMapFocus, useMapFocusRequest } from '../../../lib/mapFocus';
import { ATTRIBUTE_LABEL, attributeChanges, clearDeviceAttributeClip, copyDeviceAttribute, useDeviceAttributeClip, type DeviceAttributeClip } from '../../../lib/deviceAttributeClipboard';
import { bulkErrorMessages, useBulkUpdateDevices } from '../../devices/api/bulkUpdateDevices';
import { fmtDuration } from '../../device-page/lib/format';
import type { AlertStateChangedPayload, Device, DeviceRebootedPayload, DeviceStatus, FaceSensorReading, InterfaceUtilUpdatedPayload } from '../../../types';

/** Compare two devices' face-sensor label sets by value, so a routine refetch that returns the
 *  same readings doesn't re-render the card (GitHub #40). */
function sameFace(a: FaceSensorReading[], b: FaceSensorReading[]): boolean {
    if (a.length !== b.length) return false;
    for (let i = 0; i < a.length; i++) {
        if (a[i].name !== b[i].name || a[i].value !== b[i].value || a[i].unit !== b[i].unit) return false;
    }
    return true;
}

// Defined at module level so React Flow doesn\'t re-render the whole graph each render.
const nodeTypes = { device: DeviceNode, portal: MapPortalNode, childmap: ChildMapNode, note: MapNoteNode, image: MapImageNode };
const edgeTypes = { util: UtilEdge, mapLink: MapLinkEdge, childLink: ChildLinkEdge };

// Child-map nodes are keyed with this prefix so they never collide with device ids.
const CHILD_PREFIX = 'childmap:';
const childNodeId = (mapId: number) => `${CHILD_PREFIX}${mapId}`;
const childMapId = (nodeId: string) => Number(nodeId.slice(CHILD_PREFIX.length));
// Note nodes get their own prefix too.
const NOTE_PREFIX = 'note:';
const noteNodeId = (id: number) => `${NOTE_PREFIX}${id}`;
const noteId = (nodeId: string) => Number(nodeId.slice(NOTE_PREFIX.length));
const IMAGE_PREFIX = 'image:'; // pictures placed on the map (GitHub #53)
const imageNodeId = (id: number) => `${IMAGE_PREFIX}${id}`;
const imageId = (nodeId: string) => Number(nodeId.slice(IMAGE_PREFIX.length));

const miniColor: Record<DeviceStatus, string> = {
    up: '#34d399',
    down: '#f43f5e',
    unknown: '#52525b',
};

// Auto-layout algorithms offered by the "Tidy ▾" menu. The LR tree
// reuses the TreeStructure glyph rotated 90 deg so it reads as a sideways hierarchy.
const LAYOUTS: { kind: LayoutKind; label: string; Icon: typeof TreeStructure; iconClass?: string }[] = [
    { kind: 'smart', label: 'Smart (recommended)', Icon: Sparkle },
    { kind: 'dependency', label: 'Dependency (from selected)', Icon: TreeStructure },
    { kind: 'tree-tb', label: 'Vertical tree', Icon: TreeStructure },
    { kind: 'tree-lr', label: 'Horizontal tree', Icon: TreeStructure, iconClass: '-rotate-90' },
    { kind: 'radial', label: 'Radial', Icon: CircleDashed },
    { kind: 'force', label: 'Force-directed', Icon: Graph },
];

// "Align and Distribute" options in the Tidy menu - act on the selected device cards (2+ to
// align, 3+ to distribute; see ALIGN_MIN).
const ALIGNS: { kind: AlignKind; Icon: typeof AlignLeft }[] = [
    { kind: 'left', Icon: AlignLeft },
    { kind: 'hcenter', Icon: AlignCenterHorizontal },
    { kind: 'right', Icon: AlignRight },
    { kind: 'top', Icon: AlignTop },
    { kind: 'vmiddle', Icon: AlignCenterVertical },
    { kind: 'bottom', Icon: AlignBottom },
    { kind: 'hdistribute', Icon: Columns },
    { kind: 'vdistribute', Icon: Rows },
];
// Fallback card size before React Flow has measured a node (matches lib/layout).
const CARD_W = 208;
// Where an unmoved inter-map portal is drawn: this far right of its device, each further portal
// of the same device this far below the last.
const PORTAL_DX = 280;
const PORTAL_DY = 64;
const CARD_H = 84;

// Segmented-pill button for the curved/straight edge-style toggle.
const edgeBtn = (active: boolean): string =>
    `grid h-7 w-7 place-items-center rounded-full transition-colors duration-200 ease-fluid ${
        active ? 'bg-white/10 text-emerald-300 ring-1 ring-white/15' : 'text-white/45 hover:text-white/80'
    }`;

/** Right-clicks on these keep the browser's menu: text being edited, and links. */
function keepsBrowserMenu(target: EventTarget | null): boolean {
    if (!(target instanceof Element)) return false; // an Element, not HTMLElement: an icon inside a link is SVG
    if (target instanceof HTMLElement && (target.isContentEditable || target.tagName === 'TEXTAREA' || target.tagName === 'INPUT')) return true;
    return target.closest('a') !== null;
}

/** A note's first line, minus any Markdown marker in front - how a menu or dialog names it. */
function noteHeading(text: string | undefined): string {
    return (text ?? '').split('\n')[0].replace(/^\s*(#+|[-*+>]|\d+\.)\s+/, '').trim();
}

export function MapCanvas() {
    const isAdmin = useIsAdmin();
    const activeMapId = useActiveMapId();
    // Only this map's devices, not the fleet (GitHub #22) - everything below that looks a device
    // up in `devices` is looking at something drawn on this canvas.
    const { data: liveDevices, isLoading } = useMapDevices(activeMapId);
    const { data: liveLinks } = useMapLinks(activeMapId);
    // History playback (GitHub #22): while it's on, `devices` / `links` are the frozen frame and
    // `play.util` etc stand in for the socket-fed state below, which carries on unseen.
    const play = useMapCanvasPlayback(activeMapId, liveDevices, liveLinks);
    const { devices, links } = play;
    const canDrag = isAdmin && !play.pb.active; // nothing moves while looking at the past
    const { data: faceSensors } = useFaceSensors(); // custom SNMP readings shown on device cards (#40)
    const edgeStyle = useEdgeStyle(); // curved (default) / straight link geometry
    const edgeAttach = useEdgeAttach(); // 'auto' floats links to the facing side; 'fixed' keeps pinned sides
    const portalsShown = usePortalsShown(); // inter-map portals drawn (env default, toolbar toggle)
    const layoutKind = useLayoutKind(); // last-applied auto-layout algorithm
    const selectedDeviceId = useSelectedDeviceId(); // focus its links, fade the rest
    const { data: mapDetail } = useMap(activeMapId); // membership + per-map positions + inter-map links
    const savePositions = useSaveMapPositions(); // one request per gesture, optimistic (GitHub #44)
    const removeChildMap = useRemoveChildMap();
    const createMapLink = useCreateMapLink();
    const updateLink = useUpdateLink();
    const updateMapLink = useUpdateMapLink();
    const captureSnapshot = useCaptureLayoutSnapshot();
    const undoLayoutMut = useUndoLayout();
    const { data: snapshotCount = 0 } = useLayoutSnapshotCount(activeMapId);
    const deleteMapLink = useDeleteMapLink();
    const createMapNote = useCreateMapNote();
    const updateMapNote = useUpdateMapNote();
    const createMapImage = useCreateMapImage();
    const updateMapImage = useUpdateMapImage();
    const deleteMapImage = useDeleteMapImage();
    const deleteLink = useDeleteLink();
    const addToMap = useAddDeviceToMap();
    const removeFromMap = useRemoveDeviceFromMap();
    const removeManyFromMap = useRemoveDevicesFromMap();
    // Node menu on a multi-selection > Remove from this map: waits for a confirmation.
    const [removeIds, setRemoveIds] = useState<number[] | null>(null);
    const updateDevice = useUpdateDevice(); // node menu: clear a parent without opening the picker
    // Node menu: Copy attribute / Paste onto the selection (one all-or-nothing bulk edit).
    const attributeClip = useDeviceAttributeClip();
    const bulkUpdate = useBulkUpdateDevices();
    // Pasting onto two or more devices asks first: it overwrites the attribute on all of them.
    const [confirmPaste, setConfirmPaste] = useState<{ clip: DeviceAttributeClip; ids: number[] } | null>(null);
    const pasteAttribute = (clip: DeviceAttributeClip, ids: number[]) => {
        const what = ATTRIBUTE_LABEL[clip.kind];
        const where = ids.length === 1 ? '1 device' : `${ids.length} devices`;
        bulkUpdate.mutate(
            { ids, changes: attributeChanges(clip) },
            {
                onSuccess: () => pushToast({ title: `Pasted ${what} to ${where}`, detail: `From ${clip.fromName}`, tone: 'info' }),
                onError: (err) => pushToast({ title: `Couldn't paste the ${what} - nothing was changed`, detail: (() => {
                        const msgs = bulkErrorMessages(err);
                        return msgs.length > 4 ? `${msgs.slice(0, 4).join(' ')} (+${msgs.length - 4} more)` : msgs.join(' ');
                    })(), tone: 'down' }),
            },
        );
    };
    const { fitView, screenToFlowPosition, getNodes, getEdges } = useReactFlow();
    const theme = useTheme();
    const highContrast = useContrast() === 'high';
    // Dot grid (toolbar toggle; size + colour in Settings > Theme). The size is the snap grid too.
    const showGrid = useMapGrid();
    const gridSize = useMapGridSize();
    const gridColor = useMapGridColor(theme === 'light' ? 'light' : 'dark');
    // Fit tighter in high contrast so nodes (and their text) land as large as the screen allows.
    const fitPad = highContrast ? 0.08 : 0.3;
    // The toolbar is a strip above the map (not an overlay), so the canvas starts below it. Its
    // height changes when the rows wrap, so measure it instead of hard-coding one.
    // A state-held element (not a ref + [] effect): the map shows "Loading..." first, so the toolbar
    // mounts later and an effect that only ran once would never see it.
    const [toolbarEl, setToolbarEl] = useState<HTMLDivElement | null>(null);
    const [toolbarH, setToolbarH] = useState(0);
    useLayoutEffect(() => {
        if (!toolbarEl) return;
        const measure = () => setToolbarH(toolbarEl.offsetHeight);
        measure();
        const ro = new ResizeObserver(measure);
        ro.observe(toolbarEl);
        return () => ro.disconnect();
    }, [toolbarEl]);

    const [nodes, setNodes, onNodesChange] = useNodesState<Node>([]);
    const [edges, setEdges, onEdgesChange] = useEdgesState<Edge>([]);
    const [util, setUtil] = useState<UtilMap>({});
    const [deviceUtil, setDeviceUtil] = useState<Record<number, number | null>>({});
    const [deviceLoad, setDeviceLoad] = useState<Record<number, number | null>>({});
    // Add-device / add-internet-object dialog (null = closed). defaults preset the internet stub.
    // `near`: a clone (node menu > New device from this) lands beside its source card, not mid-screen.
    const [deviceDialog, setDeviceDialog] = useState<{ defaults?: DeviceDialogDefaults; near?: { x: number; y: number } } | null>(null);
    const [pending, setPending] = useState<PendingLink | null>(null);
    const [historyLinkId, setHistoryLinkId] = useState<number | null>(null);
    // Which tab the link dialog opens on: a click or O shows the history, E (or Edit link) the editor.
    const [historyTab, setHistoryTab] = useState<'history' | 'edit'>('history');
    const openLink = useCallback((id: number, tab: 'history' | 'edit' = 'history') => {
        setHistoryTab(tab);
        setHistoryLinkId(id);
    }, []);
    // Pointer over a device link (its wire or its label) -> the ports-on-each-end hover card.
    const [linkHover, setLinkHover] = useState<LinkHover | null>(null);
    useEffect(() => setLinkHover(null), [activeMapId]); // a link can be on more than one map
    const [deleteLinkId, setDeleteLinkId] = useState<number | null>(null);
    const [addChildMap, setAddChildMap] = useState(false); // "Add map" dialog (place a child map)
    const [addImage, setAddImage] = useState(false); // image library picker (GitHub #53)
    const [deleteMapLinkId, setDeleteMapLinkId] = useState<number | null>(null);
    const [editMapLinkId, setEditMapLinkId] = useState<number | null>(null);
    const [detachChildId, setDetachChildId] = useState<number | null>(null); // remove a child-map node from this canvas
    const [showChildLinks, setShowChildLinks] = useState(true); // toggle the aggregated device links between child maps (GitHub #9)
    const [layoutMenu, setLayoutMenu] = useState(false); // the "Tidy ▾" layout-algorithm dropdown
    const [toolsMenu, setToolsMenu] = useState(false); // mobile: all map tools behind one overflow button
    // The overflow menu can be taller than a short window: cap it at the room below its button
    // (re-measured on open and on resize) and let it scroll, so nothing is cut off at the bottom.
    const toolsMenuAnchor = useRef<HTMLDivElement>(null);
    const [toolsMenuMaxH, setToolsMenuMaxH] = useState<number | undefined>(undefined);
    useLayoutEffect(() => {
        if (!toolsMenu) return;
        const measure = () => {
            const box = toolsMenuAnchor.current?.getBoundingClientRect();
            // 8px gap below the button (mt-2) + 12px clear of the window's bottom edge.
            if (box) setToolsMenuMaxH(Math.max(160, window.innerHeight - box.bottom - 20));
        };
        measure();
        window.addEventListener('resize', measure);
        return () => window.removeEventListener('resize', measure);
    }, [toolsMenu]);
    // Right-click device management (GitHub #45): the node menu, and the dialogs it opens.
    const [nodeMenu, setNodeMenu] = useState<NodeMenuState | null>(null);
    const [portalMenu, setPortalMenu] = useState<PortalMenuState | null>(null); // right-click an inter-map portal
    const resetPortal = useResetPortalPosition();
    const [parentForId, setParentForId] = useState<number | null>(null); // parent picker
    const [deleteDeviceId, setDeleteDeviceId] = useState<number | null>(null); // delete confirmation
    const [bulkEditIds, setBulkEditIds] = useState<number[] | null>(null); // bulk edit of a multi-selection
    const [editDeviceId, setEditDeviceId] = useState<number | null>(null); // E / Edit device... on one device
    // Backspace / Delete on a selection, or Delete N devices from the menu: one confirmation for all of it.
    const [deletePlan, setDeletePlan] = useState<DeletePlan | null>(null);
    // Right-click a link (device link or a drawn link between child maps), or a child-map card.
    const [linkMenu, setLinkMenu] = useState<{ kind: 'link' | 'maplink'; id: number; x: number; y: number } | null>(null);
    const [childMenu, setChildMenu] = useState<{ mapId: number; x: number; y: number } | null>(null);
    const [traceDeviceId, setTraceDeviceId] = useState<number | null>(null); // node menu > Trace
    const [upgradeDeviceId, setUpgradeDeviceId] = useState<number | null>(null); // node menu > Upgrade (confirm)
    const upgrade = useUpgradeDevices();
    // Node menu > Add to another map: the devices (with where they sit here) + the header label.
    const [addToOtherMap, setAddToOtherMap] = useState<{ devices: { deviceId: number; x: number; y: number }[]; title: string } | null>(null);
    // Arrange in grid (Tidy menu): the settings dialog, then "click where it goes" on the map.
    // The cards are captured when Arrange is pressed, so the click only has to say where.
    const [gridDialog, setGridDialog] = useState(false);
    const [gridPlace, setGridPlace] = useState<{ cards: GridCard[]; choice: GridArrangeChoice } | null>(null);
    const [gridHover, setGridHover] = useState<{ x: number; y: number } | null>(null); // snapped top-left under the pointer
    // Right-click a note (copy / duplicate / delete) or the empty canvas (paste / add a note).
    const [noteMenu, setNoteMenu] = useState<{ ids: number[]; x: number; y: number } | null>(null);
    // Notes waiting on "Delete?" - from the note menu or the card's own delete button.
    const [confirmDeleteNoteIds, setConfirmDeleteNoteIds] = useState<number[] | null>(null);
    const [paneMenu, setPaneMenu] = useState<{ x: number; y: number; at: { x: number; y: number } } | null>(null);
    // The canvas wrapper: keyboard shortcuts only act while focus is inside it (or on nothing).
    const [canvasEl, setCanvasEl] = useState<HTMLDivElement | null>(null);

    // Stable so threading it into edge data doesn\'t churn the edge-build effect.
    const requestDelete = useCallback((linkId: number) => setDeleteLinkId(linkId), []);
    const requestDetachChild = useCallback((childId: number) => setDetachChildId(childId), []);

    // This map\'s device placements + which links cross to another map.
    const posById = useMemo<Record<number, { x: number; y: number }>>(() => {
        const m: Record<number, { x: number; y: number }> = {};
        for (const p of mapDetail?.positions ?? []) m[p.device_id] = { x: p.x, y: p.y };
        return m;
    }, [mapDetail]);
    const memberSet = useMemo(() => new Set((mapDetail?.positions ?? []).map((p) => p.device_id)), [mapDetail]);
    const interMapLinks = useMemo(() => mapDetail?.inter_map_links ?? [], [mapDetail]);
    const mapDevices = useMemo(() => (devices ?? []).filter((d) => memberSet.has(d.id)), [devices, memberSet]);
    const intraLinks = useMemo(
        () => (links ?? []).filter((l) => memberSet.has(l.a_device_id) && memberSet.has(l.b_device_id)),
        [links, memberSet],
    );
    // Whether any link on this map carries an OSPF cost - gates the OSPF label control (GitHub #22).
    const hasOspfCost = useMemo(
        () => intraLinks.some((l) => l.a_interface?.ospf_cost != null || l.b_interface?.ospf_cost != null),
        [intraLinks],
    );
    // Child-map nodes placed on this canvas + the manual links between them (GitHub #9).
    const childMaps = useMemo(() => mapDetail?.child_maps ?? [], [mapDetail]);
    const mapLinks = useMemo(() => mapDetail?.map_links ?? [], [mapDetail]);
    // Free-text annotations (GitHub #11). A label placed on the geo map (GitHub #52) belongs there.
    const mapNotes = useMemo(() => (mapDetail?.map_notes ?? []).filter((n) => n.latitude == null), [mapDetail]);
    // Copy / paste / duplicate notes, across maps (right-click menus + Ctrl/Cmd C, V, D).
    const noteClip = useNoteClipboard({ mapId: activeMapId, enabled: canDrag && gridPlace === null, notes: mapNotes, nodes, canvasEl, setNodes });
    const mapImages = useMemo(() => mapDetail?.map_images ?? [], [mapDetail]); // placed pictures (GitHub #53)
    const childDeviceLinks = useMemo(() => mapDetail?.child_device_links ?? [], [mapDetail]); // real device links crossing child maps (GitHub #9)

    // Live throughput -> util map (folded by useMapChannel from InterfaceUtilUpdated).
    const handleUtil = useCallback((payload: InterfaceUtilUpdatedPayload) => {
        setUtil((prev) => {
            const next = { ...prev };
            for (const dev of payload.devices) {
                for (const f of dev.interfaces) {
                    next[f.interface_id] = { in: f.util_in, out: f.util_out, bin: f.bps_in, bout: f.bps_out };
                }
            }
            return next;
        });
        // A frame can carry only `ports` (the rest of a device someone has open, split off to fit),
        // those aren't link ends and say nothing about the tile, so skip them rather than null it.
        setDeviceUtil((prev) => {
            const next = { ...prev };
            for (const dev of payload.devices) {
                if (dev.interfaces.length === 0) continue;
                let max: number | null = null;
                for (const f of dev.interfaces) {
                    for (const v of [f.util_in, f.util_out]) {
                        if (v !== null && (max === null || v > max)) max = v;
                    }
                }
                next[dev.device_id] = max;
            }
            return next;
        });
        // Busiest absolute throughput (bps) per device - the LOAD tile falls back to this when
        // no interface speed is known, so util% is null but there's still real traffic to show.
        setDeviceLoad((prev) => {
            const next = { ...prev };
            for (const dev of payload.devices) {
                if (dev.interfaces.length === 0) continue;
                let max: number | null = null;
                for (const f of dev.interfaces) {
                    for (const v of [f.bps_in, f.bps_out]) {
                        if (v !== null && (max === null || v > max)) max = v;
                    }
                }
                next[dev.device_id] = max;
            }
            return next;
        });
    }, []);
    // Coalesce status-change toasts. A single flip still shows its own toast; a storm (large
    // fleet, or many devices flapping at once) collapses into one "N down, M back online"
    // summary per window instead of a firehose of individual toasts.
    const statusBuf = useRef<{ up: number; down: number; n: number; lastId: number; lastName: string; lastStatus: DeviceStatus }>(
        { up: 0, down: 0, n: 0, lastId: 0, lastName: '', lastStatus: 'unknown' },
    );
    const statusFlush = useRef<ReturnType<typeof setTimeout> | null>(null);
    const handleStatus = useCallback((e: { id: number; name: string; status: DeviceStatus }) => {
        const b = statusBuf.current;
        if (e.status === 'up') b.up++;
        else if (e.status === 'down') b.down++;
        b.n++;
        b.lastId = e.id;
        b.lastName = e.name;
        b.lastStatus = e.status;
        if (statusFlush.current) return; // a flush is already scheduled; keep accumulating
        statusFlush.current = setTimeout(() => {
            const s = statusBuf.current;
            // Status toasts always time out (the map dots and Alerts page carry the durable
            // record), and are keyed so a flapping device updates one toast instead of
            // stacking a duplicate every cycle.
            if (s.n === 1) {
                pushToast({
                    title: `${s.lastName} is ${s.lastStatus}`,
                    detail: s.lastStatus === 'down' ? 'No longer responding to ping' : s.lastStatus === 'up' ? 'Back online' : undefined,
                    tone: s.lastStatus === 'up' ? 'up' : s.lastStatus === 'down' ? 'down' : 'info',
                    key: `device-status-${s.lastId}`,
                }, 10000);
            } else {
                const parts: string[] = [];
                if (s.down) parts.push(`${s.down} down`);
                if (s.up) parts.push(`${s.up} back online`);
                pushToast({
                    title: parts.join(', '),
                    detail: `${s.n} devices changed state`,
                    tone: s.down >= s.up ? 'down' : 'up',
                    key: 'device-status-summary',
                }, 10000);
            }
            statusBuf.current = { up: 0, down: 0, n: 0, lastId: 0, lastName: '', lastStatus: 'unknown' };
            statusFlush.current = null;
        }, 3000);
    }, []);
    // Port alerts on the map screen (GitHub #22): a port going down (or a per-port optical / throughput
    // alert) pops up like a device outage does. Only port-level alerts - device up/down already has
    // its own toast above. Coalesced the same way, so a switch reboot taking 24 ports down is one
    // summary, not 24 toasts. Which ports count is whatever the alert policy watches.
    const alertBuf = useRef<{ down: number; up: number; last: AlertStateChangedPayload | null }>({ down: 0, up: 0, last: null });
    const alertFlush = useRef<ReturnType<typeof setTimeout> | null>(null);
    const handleAlert = useCallback((e: AlertStateChangedPayload) => {
        if (e.interface_id === null) return;
        const b = alertBuf.current;
        if (e.state === 'firing') b.down++;
        else b.up++;
        b.last = e;
        if (alertFlush.current) return;
        alertFlush.current = setTimeout(() => {
            const a = alertBuf.current;
            if (a.down + a.up === 1 && a.last) {
                pushToast({
                    title: a.last.state === 'firing' ? 'Port alert' : 'Port alert cleared',
                    detail: a.last.message,
                    tone: a.last.state === 'firing' ? 'down' : 'up',
                    key: `port-alert-${a.last.interface_id}`,
                }, 10000);
            } else {
                const parts: string[] = [];
                if (a.down) parts.push(`${a.down} port alert${a.down === 1 ? '' : 's'}`);
                if (a.up) parts.push(`${a.up} cleared`);
                pushToast({ title: parts.join(', '), detail: 'See the Alerts page for the list', tone: a.down >= a.up ? 'down' : 'up', key: 'port-alert-summary' }, 10000);
            }
            alertBuf.current = { down: 0, up: 0, last: null };
            alertFlush.current = null;
        }, 3000);
    }, []);
    useEffect(() => () => { if (alertFlush.current) clearTimeout(alertFlush.current); }, []);
    // Reboots (uptime went backwards on the metrics poll), coalesced the same way: a power blip
    // restarting a whole site is one "12 devices rebooted", not a toast each.
    const rebootBuf = useRef<{ n: number; last: DeviceRebootedPayload | null }>({ n: 0, last: null });
    const rebootFlush = useRef<ReturnType<typeof setTimeout> | null>(null);
    const handleReboot = useCallback((e: DeviceRebootedPayload) => {
        const b = rebootBuf.current;
        b.n++;
        b.last = e;
        if (rebootFlush.current) return;
        rebootFlush.current = setTimeout(() => {
            const r = rebootBuf.current;
            if (r.n === 1 && r.last) {
                const was = r.last.previous_uptime_s !== null ? ` (was up ${fmtDuration(r.last.previous_uptime_s)})` : '';
                pushToast({ title: `${r.last.name} rebooted${was}`, detail: 'Uptime went backwards on the last poll', tone: 'info', key: `device-reboot-${r.last.device_id}` }, 10000);
            } else {
                pushToast({ title: `${r.n} devices rebooted`, detail: 'See each device page Events tab', tone: 'info', key: 'device-reboot-summary' }, 10000);
            }
            rebootBuf.current = { n: 0, last: null };
            rebootFlush.current = null;
        }, 3000);
    }, []);
    useEffect(() => () => { if (rebootFlush.current) clearTimeout(rebootFlush.current); }, []);
    useMapChannel(handleUtil, handleStatus, handleAlert, handleReboot);

    const statusById = useMemo<Record<number, DeviceStatus>>(
        () => Object.fromEntries((devices ?? []).map((d) => [d.id, d.status])),
        [devices],
    );
    const statusRef = useRef(statusById);
    statusRef.current = statusById;
    const deviceUtilRef = useRef(deviceUtil);
    deviceUtilRef.current = play.deviceUtil ?? deviceUtil;
    const deviceLoadRef = useRef(deviceLoad);
    deviceLoadRef.current = play.deviceLoad ?? deviceLoad;
    // Current data read inside the (membership-keyed) rebuild effect, so it doesn't need to
    // list these as deps and re-run on every data refetch.
    const mapDevicesRef = useRef(mapDevices);
    mapDevicesRef.current = mapDevices;
    const interMapLinksRef = useRef(interMapLinks);
    interMapLinksRef.current = interMapLinks;
    const posByIdRef = useRef(posById);
    posByIdRef.current = posById;
    const childMapsRef = useRef(childMaps);
    childMapsRef.current = childMaps;
    const mapNotesRef = useRef(mapNotes);
    mapNotesRef.current = mapNotes;
    const mapImagesRef = useRef(mapImages);
    mapImagesRef.current = mapImages;
    const faceSensorsRef = useRef(faceSensors);
    faceSensorsRef.current = faceSensors;
    const activeMapIdRef = useRef(activeMapId);
    activeMapIdRef.current = activeMapId;

    // A stable signature of *which* nodes are on the map and *where* - NOT their live data.
    // The full node rebuild keys off this so a metrics/status update (every ~30s) patches data
    // in place instead of replacing every node (which would drop the React Flow selection and
    // flicker the canvas).
    const membershipKey = useMemo(
        () =>
            mapDevices
                .map((d) => {
                    const p = posById[d.id] ?? { x: d.map_x, y: d.map_y };
                    return `${d.id}@${Math.round(p.x)},${Math.round(p.y)}`;
                })
                .join('|') +
            '#' +
            interMapLinks.map((il) => `${il.id}@${il.portal_x ?? ''},${il.portal_y ?? ''}`).join('|') +
            '#' +
            childMaps.map((c) => `${c.id}@${Math.round(c.node_x ?? 0)},${Math.round(c.node_y ?? 0)}`).join('|') +
            '#' +
            mapNotes.map((n) => `${n.id}@${Math.round(n.x)},${Math.round(n.y)}:${n.color ?? ''}:${n.background ?? ''}:${n.size ?? ''}:${n.text}`).join('|') +
            '#' +
            mapImages.map((i) => `${i.id}@${Math.round(i.x)},${Math.round(i.y)}:${Math.round(i.width)}`).join('|'),
        [mapDevices, posById, interMapLinks, childMaps, mapNotes, mapImages],
    );

    // Map devices -> nodes, positioned per-map; plus a portal node per inter-map link. Rebuilds
    // only when the membership/positions change (membershipKey), reading current data from refs.
    useEffect(() => {
        const deviceNodes: Node[] = mapDevicesRef.current.map((d) => ({
            id: String(d.id),
            type: 'device',
            position: posByIdRef.current[d.id] ?? { x: d.map_x, y: d.map_y },
            data: {
                label: displayName(d),
                mgmt_ip: d.mgmt_ip,
                status: d.status,
                device_type: d.device_type,
                icon: d.icon,
                icon_color: d.icon_color,
                vendor: d.vendor,
                model: d.model,
                util: deviceUtilRef.current[d.id] ?? null,
                load: deviceLoadRef.current[d.id] ?? null,
                cpu: d.cpu_pct,
                mem: d.mem_used_pct,
                temp: d.temp_c,
                rtt_ms: d.rtt_ms,
                loss_pct: d.loss_pct,
                latency_good_ms: d.latency_good_ms,
                latency_bad_ms: d.latency_bad_ms,
                faceSensors: faceSensorsRef.current?.[d.id] ?? [],
            },
        }));
        const perDevice: Record<number, number> = {};
        // Hidden portals are simply left out; their saved positions are untouched (a position
        // save only covers the nodes on the canvas).
        const portalNodes: Node[] = (portalsShown ? interMapLinksRef.current : []).map((il) => {
            const base = posByIdRef.current[il.local_device_id] ?? { x: 0, y: 0 };
            const i = (perDevice[il.local_device_id] = (perDevice[il.local_device_id] ?? 0) + 1);
            // Saved drag position if the operator moved it; else auto-place near its device.
            const position =
                il.portal_x != null && il.portal_y != null
                    ? { x: il.portal_x, y: il.portal_y }
                    : { x: base.x + PORTAL_DX, y: base.y + (i - 1) * PORTAL_DY };
            return {
                id: `portal:${il.id}`,
                type: 'portal',
                position,
                data: {
                    deviceName: il.remote_device_name ?? 'device',
                    mapName: il.remote_map_name ?? 'other map',
                    mapId: il.remote_map_id,
                    bps: il.bps,
                    util: il.util,
                },
                draggable: canDrag,
                selectable: true,
            };
        });
        // Child-map nodes placed on this overview canvas (GitHub #9).
        const childNodes: Node[] = childMapsRef.current.map((c, i) => ({
            id: childNodeId(c.id),
            type: 'childmap',
            position: { x: c.node_x ?? 40 + (i % 5) * 240, y: c.node_y ?? 40 + Math.floor(i / 5) * 140 },
            data: { mapId: c.id, name: c.name, deviceCount: c.device_count, onDetach: isAdmin ? () => requestDetachChild(c.id) : undefined },
            draggable: canDrag,
            selectable: true,
        }));
        // Free-text notes / labels (GitHub #11).
        const noteNodes: Node[] = mapNotesRef.current.map((n) => ({
            id: noteNodeId(n.id),
            type: 'note',
            position: { x: n.x, y: n.y },
            data: {
                noteId: n.id, text: n.text, color: n.color, background: n.background, size: n.size, editable: isAdmin,
                onSave: isAdmin ? (text: string) => { const m = activeMapIdRef.current; if (m !== null) updateMapNote.mutate({ mapId: m, noteId: n.id, text }); } : undefined,
                onSaveStyle: isAdmin ? (patch: MapNoteStylePatch) => { const m = activeMapIdRef.current; if (m !== null) updateMapNote.mutate({ mapId: m, noteId: n.id, ...patch }); } : undefined,
                onRemove: isAdmin ? () => setConfirmDeleteNoteIds([n.id]) : undefined,
            },
            draggable: canDrag,
            selectable: true,
        }));
        // Pictures from the image library (GitHub #53), drawn under the devices.
        const imageNodes: Node[] = mapImagesRef.current.filter((i) => i.asset).map((i) => ({
            id: imageNodeId(i.id),
            type: 'image',
            position: { x: i.x, y: i.y },
            zIndex: -1,
            data: {
                imageId: i.id, assetId: i.asset!.id, name: i.asset!.name, width: i.width,
                aspect: i.asset!.width > 0 ? i.asset!.height / i.asset!.width : 1,
                editable: isAdmin,
                onResized: isAdmin ? (width: number, x: number, y: number) => { const m = activeMapIdRef.current; if (m !== null) updateMapImage.mutate({ mapId: m, imageId: i.id, width, x, y }); } : undefined,
                onRemove: isAdmin ? () => { const m = activeMapIdRef.current; if (m !== null) deleteMapImage.mutate({ mapId: m, imageId: i.id }); } : undefined,
            },
            draggable: canDrag,
            selectable: true,
        }));
        // Carry each node's selection and measured size across the rebuild. A position save patches
        // the cached positions (and so membershipKey) the moment a drag ends; a fresh node object
        // without `measured` makes React Flow re-measure it (edges jump until it does), and losing
        // the selection would make a group impossible to nudge twice in a row (GitHub #44).
        // Notes just pasted or duplicated arrive here with the refetch: they become the selection.
        setNodes((prev) => {
            const prevById = new Map(prev.map((n) => [n.id, n]));
            const built = [...imageNodes, ...deviceNodes, ...portalNodes, ...childNodes, ...noteNodes];
            const pick = new Set(built.filter((n) => !prevById.has(n.id) && noteClip.isPendingSelect(n.id)).map((n) => n.id));
            return built.map((n) => {
                const p = prevById.get(n.id);
                if (pick.size > 0) return { ...n, measured: p?.measured, selected: pick.has(n.id) };
                return p ? { ...n, measured: p.measured, selected: p.selected } : n;
            });
        });
    }, [membershipKey, setNodes, isAdmin, canDrag, portalsShown]);

    // Intra-map links -> util edges; inter-map links -> dashed portal edges. Seed util.
    useEffect(() => {
        const utilEdges: Edge[] = intraLinks.map((l) => ({
            id: String(l.id),
            source: String(l.a_device_id),
            target: String(l.b_device_id),
            // Bind to the exact sides the operator dragged (persisted per end). Without a
            // handle we leave it undefined so UtilEdge floats to the facing side as before.
            sourceHandle: l.a_handle ?? undefined,
            targetHandle: l.b_handle ?? undefined,
            type: 'util',
            data: {
                ...computeData(metaOf(l), linkUtil(l), statusRef.current),
                mediaType: l.media_type,
                onRemove: isAdmin ? () => requestDelete(l.id) : undefined,
                onHover: (at: { x: number; y: number } | null) => setLinkHover(at ? { linkId: l.id, ...at } : null),
            },
        }));
        const interEdges: Edge[] = (portalsShown ? interMapLinks : []).map((il) => ({
            id: `inter:${il.id}`,
            source: String(il.local_device_id),
            target: `portal:${il.id}`,
            animated: true,
            deletable: false,
            reconnectable: false, // portals aren't operator-reconnectable
            style: { stroke: 'rgba(129,140,248,0.55)', strokeDasharray: '6 4' },
        }));
        // Manual device-less links between child-map nodes (GitHub #9), styled by medium.
        const mapLinkEdges: Edge[] = mapLinks.map((ml) => ({
            id: `maplink:${ml.id}`,
            source: childNodeId(ml.a_map_id),
            target: childNodeId(ml.b_map_id),
            sourceHandle: ml.a_handle ?? undefined,
            targetHandle: ml.b_handle ?? undefined,
            type: 'mapLink',
            data: { mediaType: ml.media_type, label: ml.label, onRemove: isAdmin ? () => setDeleteMapLinkId(ml.id) : undefined },
        }));
        // Aggregated real device links crossing between child maps (GitHub #9) - one per pair,
        // toggleable so an overview can show its actual wiring without a tangle.
        const childLinkEdges: Edge[] = showChildLinks
            ? childDeviceLinks.map((cl) => ({
                id: `childlink:${cl.a_map_id}-${cl.b_map_id}`,
                source: childNodeId(cl.a_map_id),
                target: childNodeId(cl.b_map_id),
                type: 'childLink',
                selectable: false,
                deletable: false,
                reconnectable: false,
                data: { count: cl.count },
            }))
            : [];
        setEdges([...bundleParallel(utilEdges), ...interEdges, ...mapLinkEdges, ...childLinkEdges]);

        setUtil((prev) => {
            const base: UtilMap = {};
            for (const l of intraLinks) Object.assign(base, linkUtil(l));
            return { ...base, ...prev };
        });
        setDeviceUtil((prev) => {
            const base: Record<number, number | null> = {};
            for (const l of intraLinks) {
                for (const [dev, iface] of [
                    [l.a_device_id, l.a_interface],
                    [l.b_device_id, l.b_interface],
                ] as const) {
                    if (!iface) continue; // ping-only end - no interface util to seed
                    const m = Math.max(iface.util_in ?? -1, iface.util_out ?? -1);
                    if (m >= 0) base[dev] = base[dev] != null ? Math.max(base[dev]!, m) : m;
                }
            }
            return { ...base, ...prev };
        });
    }, [intraLinks, interMapLinks, mapLinks, childDeviceLinks, showChildLinks, portalsShown, setEdges, requestDelete, isAdmin]);

    // Recolour util edges in place when live util (or the playback frame) or device status changes.
    const shownUtil = play.util ?? util;
    useEffect(() => {
        setEdges((eds) => eds.map((e) => (e.type === 'util' ? { ...e, data: { ...e.data, ...computeData(e.data as EdgeMeta, shownUtil, statusById) } } : e)));
    }, [shownUtil, statusById, setEdges]);

    // Patch each device node\'s busiest-util bar (and bps fallback) in place when live util changes.
    // Return the SAME node object when nothing changed, so the memoised DeviceNode skips it - on a
    // big map only the handful of cards that actually moved re-render, not every card every tick.
    const shownDeviceUtil = play.deviceUtil ?? deviceUtil;
    const shownDeviceLoad = play.deviceLoad ?? deviceLoad;
    useEffect(() => {
        setNodes((nds) => nds.map((n) => {
            if (n.type !== 'device') return n;
            const util = shownDeviceUtil[Number(n.id)] ?? null;
            const load = shownDeviceLoad[Number(n.id)] ?? null;
            const cur = n.data as { util?: number | null; load?: number | null };
            if (cur.util === util && cur.load === load) return n;
            return { ...n, data: { ...n.data, util, load } };
        }));
    }, [shownDeviceUtil, shownDeviceLoad, setNodes]);

    // Patch device data (status / metrics / name / model) in place when the devices query
    // updates - so a status or cpu/mem/temp change never rebuilds the node graph (which would
    // drop the selection and flicker). Membership changes are handled by the rebuild above.
    useEffect(() => {
        if (!devices) return;
        const byId = new Map(devices.map((d) => [d.id, d]));
        setNodes((nds) =>
            nds.map((n) => {
                if (n.type !== 'device') return n;
                const d = byId.get(Number(n.id));
                if (!d) return n;
                // Skip if none of the mirrored fields changed, so a routine poll refetch doesn't
                // re-render every card (keeps the same ref -> the memoised DeviceNode bails out).
                const c = n.data as Record<string, unknown>;
                if (
                    c.label === d.name && c.status === d.status && c.device_type === d.device_type &&
                    c.icon === d.icon && c.icon_color === d.icon_color && c.vendor === d.vendor && c.model === d.model &&
                    c.cpu === d.cpu_pct && c.mem === d.mem_used_pct && c.temp === d.temp_c &&
                    c.rtt_ms === d.rtt_ms && c.loss_pct === d.loss_pct &&
                    c.latency_good_ms === d.latency_good_ms && c.latency_bad_ms === d.latency_bad_ms
                ) return n;
                return { ...n, data: { ...n.data, label: displayName(d), status: d.status, device_type: d.device_type, icon: d.icon, icon_color: d.icon_color, vendor: d.vendor, model: d.model, cpu: d.cpu_pct, mem: d.mem_used_pct, temp: d.temp_c, rtt_ms: d.rtt_ms, loss_pct: d.loss_pct, latency_good_ms: d.latency_good_ms, latency_bad_ms: d.latency_bad_ms } };
            }),
        );
    }, [devices, setNodes]);

    // Face sensors (#40): patch each device's labels when the readings query updates, with the same
    // skip-unchanged discipline as the metrics patch so a routine refetch doesn't re-render cards.
    useEffect(() => {
        if (!faceSensors) return;
        setNodes((nds) =>
            nds.map((n) => {
                if (n.type !== 'device') return n;
                const next = faceSensors[Number(n.id)] ?? [];
                const cur = (n.data as { faceSensors?: FaceSensorReading[] }).faceSensors ?? [];
                if (sameFace(cur, next)) return n;
                return { ...n, data: { ...n.data, faceSensors: next } };
            }),
        );
    }, [faceSensors, setNodes]);

    // Selection focus: a selected device brings its own links forward and fades the rest.
    // Only touches the emphasized/dimmed flags (util fields are preserved by the spread), and
    // no-ops when nothing changed so it never fights the live-util updater above.
    useEffect(() => {
        setEdges((eds) =>
            eds.map((e) => {
                if (e.type !== 'util') return e;
                const connected = selectedDeviceId !== null && (Number(e.source) === selectedDeviceId || Number(e.target) === selectedDeviceId);
                const emphasized = connected;
                const dimmed = selectedDeviceId !== null && !connected;
                const cur = e.data as UtilEdgeData;
                if ((cur.emphasized ?? false) === emphasized && (cur.dimmed ?? false) === dimmed) return e;
                return { ...e, data: { ...cur, emphasized, dimmed } };
            }),
        );
    }, [selectedDeviceId, setEdges]);

    // Re-frame the viewport when the active map changes (once its devices have loaded).
    // Without this, switching maps keeps the previous map\'s pan/zoom and the new graph can
    // land off-screen / zoomed in. Keyed on `mapDevices` (which updates in the same render
    // as `activeMapId`), NOT the `nodes` state - that lags a render, so an earlier version
    // fitted the *previous* map\'s nodes and then skipped the real update. The ref fits each
    // map exactly once (no churn on live util ticks) and refits when you switch back later.
    const fittedMapRef = useRef<number | null>(null);
    useEffect(() => {
        if (activeMapId === null || mapDevices.length === 0) return;
        if (fittedMapRef.current === activeMapId) return;
        fittedMapRef.current = activeMapId;
        // Delay lets setNodes flush to React Flow\'s store (incl. node measurement) before framing.
        const t = setTimeout(() => fitView({ padding: fitPad, duration: 600 }), 140);
        return () => clearTimeout(t);
    }, [activeMapId, mapDevices, fitView, fitPad]);

    // Apply a computed {id -> position} map to the canvas + persist each per-map, then frame.
    // `fit: false` keeps the viewport where it is (aligning a few cards shouldn't re-frame the map).
    const applyPositions = useCallback(
        (pos: Record<number, { x: number; y: number }>, opts: { fit?: boolean } = {}) => {
            if (activeMapId === null) return;
            setNodes((nds) => nds.map((n) => (n.type === 'device' && pos[Number(n.id)] ? { ...n, position: pos[Number(n.id)] } : n)));
            // One request for the whole layout (not one per device), so a big Tidy can't half-land.
            const devices = Object.entries(pos).map(([id, p]) => ({ id: Number(id), x: p.x, y: p.y }));
            if (devices.length) savePositions.mutate({ mapId: activeMapId, devices });
            if (opts.fit !== false) setTimeout(() => fitView({ padding: fitPad, duration: 600 }), 60);
        },
        [activeMapId, setNodes, savePositions, fitView, fitPad],
    );

    // Snapshot the current on-canvas device positions (seeds the force layout + feeds Remove-overlaps).
    const currentPositions = useCallback(() => {
        const cur: Record<number, { x: number; y: number }> = {};
        for (const n of nodes) if (n.type === 'device') cur[Number(n.id)] = { x: n.position.x, y: n.position.y };
        return cur;
    }, [nodes]);

    // Snapshot the current layout server-side first (so every tidy is undoable), then apply the
    // chosen algorithm (overlap-free), persist and frame. No confirm dialog - Undo is the safety net.
    const runLayout = useCallback(
        async (kind: LayoutKind) => {
            if (activeMapId === null) return;
            setLayoutMenu(false);
            setToolsMenu(false);
            setLayoutKind(kind);
            // Dependency tidy: rooted at the selected device (its downstream branch only, the root
            // left where it sits), else the whole map from the north-most device. Auto-attach so
            // the branch's links float to the facing sides as it fans south.
            if (kind === 'dependency') setEdgeAttach('auto');
            const positions =
                kind === 'dependency'
                    ? dependencyLayout(mapDevices, intraLinks, selectedDeviceId, currentPositions())
                    : computeLayout(kind, mapDevices, intraLinks, currentPositions());
            // Snapshot the CURRENT layout and wait for it to land BEFORE moving anything, so the
            // undo point is the real pre-tidy state - not a half-applied one (the two used to race).
            try {
                await captureSnapshot.mutateAsync({ mapId: activeMapId, note: LAYOUTS.find((l) => l.kind === kind)?.label ?? kind });
            } catch {
                // Snapshot failed - still apply, just without an undo point for this tidy.
            }
            applyPositions(positions);
        },
        [activeMapId, mapDevices, intraLinks, selectedDeviceId, applyPositions, currentPositions, captureSnapshot],
    );

    // Roll back the last tidy: restore the newest server-side snapshot's positions.
    const undoLayout = useCallback(() => {
        if (activeMapId === null || snapshotCount === 0) return;
        setLayoutMenu(false);
        setToolsMenu(false);
        undoLayoutMut.mutate(activeMapId, {
            onSuccess: (r) => applyPositions(r.positions),
            onError: () => pushToast({ title: 'Nothing to undo', tone: 'info' }),
        });
    }, [activeMapId, snapshotCount, undoLayoutMut, applyPositions]);

    // Nudge only the *current* positions apart so no two cards overlap (no relayout).
    const removeOverlaps = useCallback(() => {
        if (activeMapId === null) return;
        setLayoutMenu(false);
        applyPositions(declump(currentPositions()));
    }, [activeMapId, applyPositions, currentPositions]);

    // Selected device cards - align needs two or more, distribute three. Notes, images and child maps
    // aren't included: the undo snapshot only records device positions, so moving them here
    // couldn't be undone.
    const selectedDevices = useMemo(() => nodes.filter((n) => n.type === 'device' && n.selected), [nodes]);
    const canAlign = selectedDevices.length >= 2; // any option at all (shows the section on phones)
    const alignable = (kind: AlignKind) => selectedDevices.length >= ALIGN_MIN[kind];

    // Align the selection on one edge / centre line of its bounding box. Same undo path as a
    // tidy: snapshot the current layout first (and wait for it), then move and persist.
    const alignSelected = useCallback(
        async (kind: AlignKind) => {
            if (activeMapId === null || selectedDevices.length < ALIGN_MIN[kind]) return;
            setLayoutMenu(false);
            setToolsMenu(false);
            const positions = alignBoxes(
                kind,
                selectedDevices.map((n) => ({
                    id: Number(n.id),
                    x: n.position.x,
                    y: n.position.y,
                    w: n.measured?.width ?? n.width ?? CARD_W,
                    h: n.measured?.height ?? n.height ?? CARD_H,
                })),
            );
            try {
                await captureSnapshot.mutateAsync({ mapId: activeMapId, note: ALIGN_LABEL[kind] });
            } catch {
                // Snapshot failed - still apply, just without an undo point (as runLayout does).
            }
            applyPositions(positions, { fit: false });
        },
        [activeMapId, selectedDevices, captureSnapshot, applyPositions],
    );

    // Arrange in grid: the dialog asks for the shape, gaps, sort and fill; Arrange then puts the map
    // in placement mode and the next click on it sets the grid's top-left corner (nearest snap
    // point). Device cards only, like Align, so Undo tidy covers it.
    const openGridArrange = useCallback(() => {
        setLayoutMenu(false);
        setToolsMenu(false);
        if (selectedDevices.length >= 2) setGridDialog(true);
    }, [selectedDevices.length]);

    const startGridPlace = useCallback(
        (choice: GridArrangeChoice) => {
            setGridDialog(false);
            const byId = new Map(mapDevices.map((d) => [d.id, d]));
            const nodeById = new Map(nodes.map((n) => [n.id, n]));
            const cards: GridCard[] = selectedDevices.map((n) => {
                const d = byId.get(Number(n.id));
                const card: GridCard = {
                    id: Number(n.id),
                    w: n.measured?.width ?? n.width ?? CARD_W,
                    h: n.measured?.height ?? n.height ?? CARD_H,
                    name: d ? displayName(d) : '',
                    ip: d?.mgmt_ip ?? null,
                };
                // Unmoved portals on show follow the card to its new spot, beside it: size its cell
                // to take them, so they don't land on the next card. Moved ones stay where they are.
                const portals = portalsShown
                    ? interMapLinks.filter((il) => il.local_device_id === card.id && (il.portal_x == null || il.portal_y == null)).map((il) => nodeById.get(`portal:${il.id}`))
                    : [];
                if (portals.length > 0) {
                    card.reachW = PORTAL_DX + Math.max(...portals.map((p) => p?.measured?.width ?? 0));
                    card.reachH = (portals.length - 1) * PORTAL_DY + Math.max(...portals.map((p) => p?.measured?.height ?? 0));
                }
                return card;
            });
            // Sorted once, here: the preview follows the pointer and only moves the grid.
            if (cards.length >= 2) setGridPlace({ cards: sortCards(cards, choice.order), choice });
        },
        [mapDevices, selectedDevices, nodes, portalsShown, interMapLinks],
    );

    const cancelGridPlace = useCallback(() => {
        setGridPlace(null);
        setGridHover(null);
    }, []);

    const placeGridAt = useCallback(
        async (clientX: number, clientY: number) => {
            if (!gridPlace || activeMapId === null) return;
            const { choice } = gridPlace;
            // A card taken off the map (here or by someone else) since Arrange was pressed is left out.
            const cards = gridPlace.cards.filter((c) => memberSet.has(c.id));
            cancelGridPlace();
            if (cards.length === 0) return;
            const origin = nearestSnapPoint(screenToFlowPosition({ x: clientX, y: clientY }), gridSize);
            const positions = gridPositions(cards, { ...choice, snap: gridSize }, origin);
            try {
                await captureSnapshot.mutateAsync({ mapId: activeMapId, note: 'Arrange in grid' });
            } catch {
                // Snapshot failed - still apply, just without an undo point (as runLayout does).
            }
            applyPositions(positions, { fit: false });
            // The placing click cleared React Flow's selection; keep the arranged cards selected so
            // they can be nudged or aligned straight away.
            setNodes((nds) => nds.map((n) => (n.type === 'device' && positions[Number(n.id)] ? { ...n, selected: true } : n)));
        },
        [gridPlace, activeMapId, memberSet, cancelGridPlace, screenToFlowPosition, gridSize, captureSnapshot, applyPositions, setNodes],
    );

    // Placement mode ends on Escape, a map switch, or opening playback (nothing moves in the past).
    useEffect(() => {
        if (!gridPlace) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') cancelGridPlace();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [gridPlace, cancelGridPlace]);
    useEffect(() => {
        cancelGridPlace();
        setPortalMenu(null); // a portal menu belongs to the map it was opened on
    }, [activeMapId, cancelGridPlace]);
    useEffect(() => {
        if (!canDrag) cancelGridPlace();
    }, [canDrag, cancelGridPlace]);

    // Outline of where each card would land, following the pointer.
    const gridPreview = useMemo(() => {
        if (!gridPlace || !gridHover) return [];
        const cards = gridPlace.cards.filter((c) => memberSet.has(c.id));
        const pos = gridPositions(cards, { ...gridPlace.choice, snap: gridSize }, gridHover);
        return cards.map((c) => ({ id: c.id, x: pos[c.id].x, y: pos[c.id].y, w: c.w, h: c.h }));
    }, [gridPlace, gridHover, gridSize, memberSet]);

    // Find-a-device search (React Flow has no built-in search - `fitView({ nodes })` is the
    // pan/zoom primitive). Selects it the same way a canvas click would (inspector + the
    // node\'s own selection ring), then frames just that node - capped zoom so a single card
    // doesn\'t fill the whole screen.
    const focusDevice = useCallback(
        (deviceId: number) => {
            const id = String(deviceId);
            selectDevice(deviceId);
            setInspectorOpen(true);
            setNodes((nds) => nds.map((n) => (n.id === id ? { ...n, selected: true } : n.selected ? { ...n, selected: false } : n)));
            fitView({ nodes: [{ id }], duration: 700, padding: 0.6, maxZoom: 1.2 });
        },
        [setNodes, fitView],
    );

    // Backspace / Delete (and the menus' multi-device delete): which confirmation to show. One
    // thing of a kind that already has its own dialog gets that one (a device delete counts its
    // links and children; a link names its two ends); anything else gets one dialog for the lot.
    // Links selected next to the selected devices were swept up by a box selection, so they join
    // the "attached" links, which only go when the dialog's box is ticked.
    const planDelete = useCallback(
        (mode: 'remove' | 'delete', deviceIds: number[], noteIds: number[] = [], linkIds: number[] = [], mapLinkIds: number[] = []) => {
            if (activeMapId === null) return;
            const touching = linksTouching(getEdges(), deviceIds);
            const own = linkIds.filter((id) => !touching.includes(id));
            if (deviceIds.length === 0 && own.length === 0 && mapLinkIds.length === 0) {
                if (noteIds.length > 0) setConfirmDeleteNoteIds(noteIds);
                return;
            }
            const only = (n: number) => deviceIds.length + noteIds.length + own.length + mapLinkIds.length === n;
            if (mode === 'delete' && deviceIds.length === 1 && only(1)) return setDeleteDeviceId(deviceIds[0]);
            if (own.length === 1 && only(1)) return setDeleteLinkId(own[0]);
            if (mapLinkIds.length === 1 && only(1)) return setDeleteMapLinkId(mapLinkIds[0]);
            setDeletePlan({
                mapId: activeMapId,
                mode,
                devices: deviceIds.map((id) => ({ id, name: (devices ?? []).find((d) => d.id === id)?.name ?? `device ${id}` })),
                notes: noteIds,
                links: own,
                mapLinks: mapLinkIds,
                attachedLinks: touching,
            });
        },
        [activeMapId, getEdges, devices],
    );

    // The selection keys (lib/shortcuts): O opens (Shift+O in a new tab), E edits, Backspace takes
    // devices off this map, Delete deletes them everywhere (notes and links are deleted by either,
    // always after a confirmation), Esc clears the selection. Only while the canvas is in view
    // (not under a dialog or menu) and not while placing a grid. A key the user may not use - a
    // write for a non-admin, or during playback - does nothing.
    useMapKeys((e) => {
        const key = e.key;
        if (!['o', 'O', 'e', 'Backspace', 'Delete', 'Escape'].includes(key)) return false;
        if (gridPlace || !isUncovered(canvasEl)) return false;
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
            if (!canDrag) return false;
            const anything = sel.devices.length + sel.notes.length + sel.links.length + sel.mapLinks.length > 0;
            if (!anything) return false;
            planDelete(key === 'Delete' ? 'delete' : 'remove', sel.devices, sel.notes, sel.links, sel.mapLinks);
            return true;
        }

        if (key === 'o' || key === 'O') {
            const one = soleItem(sel);
            if (!one) return false;
            if (one.kind === 'devices') {
                openDevice(one.id, e.shiftKey);
            } else if (one.kind === 'portals') {
                const il = interMapLinks.find((x) => x.id === one.id);
                if (il?.remote_map_id == null) return false;
                openMap(il.remote_map_id, il.remote_map_name ?? undefined, e.shiftKey);
            } else if (one.kind === 'childMaps') {
                openMap(one.id, childMaps.find((c) => c.id === one.id)?.name, e.shiftKey);
            } else if (one.kind === 'links') {
                openLink(one.id);
            } else {
                return false;
            }
            return true;
        }

        // E: edit. Everything editable is a write.
        if (!canDrag) return false;
        const total = Object.values(sel).reduce((n, ids) => n + ids.length, 0);
        if (sel.devices.length >= 2 && sel.devices.length === total) {
            setBulkEditIds(sel.devices);
            return true;
        }
        const one = soleItem(sel);
        if (!one) return false;
        if (one.kind === 'devices') setEditDeviceId(one.id);
        else if (one.kind === 'notes') {
            const id = noteNodeId(one.id);
            setNodes((all) => all.map((x) => (x.id === id ? { ...x, data: { ...x.data, editRequest: Date.now() } } : x)));
        } else if (one.kind === 'links') openLink(one.id, 'edit');
        else if (one.kind === 'mapLinks') setEditMapLinkId(one.id);
        else return false;
        return true;
    });

    // "Show on map" from another page (Outages, Devices, a device's page): once this map's cards
    // are on screen and measured, frame the requested one the same way the search box does.
    // The request is dropped once handled, when this map turns out not to hold the device, or when
    // the operator moves off the map it was for - so it can't fire on a later visit.
    const focusRequest = useMapFocusRequest();
    useEffect(() => {
        if (!focusRequest || focusRequest.mapId !== activeMapId) return;
        if (mapDetail?.id === activeMapId && !memberSet.has(focusRequest.deviceId)) {
            clearMapFocus(focusRequest.nonce); // not on this map (moved off it meanwhile)
            return;
        }
        const node = nodes.find((n) => n.id === String(focusRequest.deviceId) && n.type === 'device');
        if (!node?.measured?.width) return; // not drawn yet - the next nodes change retries
        clearMapFocus(focusRequest.nonce);
        focusDevice(focusRequest.deviceId);
    }, [focusRequest, activeMapId, mapDetail, memberSet, nodes, focusDevice]);
    const focusMapRef = useRef(activeMapId);
    useEffect(() => {
        const left = focusMapRef.current;
        focusMapRef.current = activeMapId;
        if (focusRequest && left === focusRequest.mapId && activeMapId !== left) clearMapFocus(focusRequest.nonce);
    }, [activeMapId, focusRequest]);

    if (isLoading) {
        return <div className="grid h-full place-items-center text-sm text-white/40">Loading map...</div>;
    }

    return (
        <>
            {/* The canvas fills what is left under the toolbar strip. React Flow ignores a user `position`/`height` on its own root, hence the wrapper. */}
            <div
                ref={setCanvasEl}
                data-map-keys
                onPointerMove={noteClip.trackPointer}
                className={`absolute inset-x-0 bottom-0 ${gridPlace ? 'mm-placing' : ''}`}
                style={{ top: toolbarH }}
                onMouseMove={
                    gridPlace
                        ? (e) => {
                              // Only a new snap point re-renders: the pointer moves far more often than that.
                              const p = nearestSnapPoint(screenToFlowPosition({ x: e.clientX, y: e.clientY }), gridSize);
                              setGridHover((prev) => (prev !== null && prev.x === p.x && prev.y === p.y ? prev : p));
                          }
                        : undefined
                }
                onMouseLeave={gridPlace ? () => setGridHover(null) : undefined}
            >
            <ReactFlow
                nodes={nodes}
                edges={edges}
                nodeTypes={nodeTypes}
                edgeTypes={edgeTypes}
                // Hide the "React Flow" attribution watermark (permitted by the MIT-licensed lib).
                proOptions={{ hideAttribution: true }}
                // Loose: any handle is both in & out - direction doesn\'t matter (floating
                // edges compute geometry from the cards, so a link\'s a/b end is cosmetic).
                connectionMode={ConnectionMode.Loose}
                // While placing a grid, a click anywhere means "here": nothing drags, connects or selects.
                nodesDraggable={canDrag && !gridPlace}
                nodesConnectable={canDrag && !gridPlace}
                elementsSelectable={!gridPlace}
                // React Flow's own delete key is off: it removed a card only from the screen and
                // deleted every link on it for good, with no confirmation. Backspace and Delete go
                // through the map's shortcuts (planDelete) and always ask first.
                deleteKeyCode={null}
                onNodesChange={onNodesChange}
                onEdgesChange={onEdgesChange}
                onNodeDragStop={(_, node, dragged) => {
                    if (!canDrag || activeMapId === null) return;
                    // A multi-select drag moves every selected node, but React Flow hands us the one
                    // under the cursor as `node` - the full set is the third argument. Persist ALL of
                    // them, in one request; saving only `node` left the rest of the group unsaved and
                    // they snapped back on the next refetch (GitHub #44).
                    const batch: Required<MapPositionBatch> = { devices: [], portals: [], child_maps: [], notes: [], images: [] };
                    for (const n of dragged.length ? dragged : [node]) {
                        const { x, y } = n.position;
                        if (n.type === 'device') batch.devices.push({ id: Number(n.id), x, y });
                        else if (n.type === 'portal') { const linkId = Number(n.id.replace('portal:', '')); if (linkId) batch.portals.push({ link_id: linkId, x, y }); }
                        else if (n.type === 'childmap') batch.child_maps.push({ id: childMapId(n.id), x, y });
                        else if (n.type === 'note') batch.notes.push({ id: noteId(n.id), x, y });
                        else if (n.type === 'image') batch.images.push({ id: imageId(n.id), x, y });
                    }
                    if (!isEmptyBatch(batch)) savePositions.mutate({ mapId: activeMapId, ...batch });
                }}
                onConnect={(c: Connection) => {
                    if (!isAdmin || !c.source || !c.target || c.source === c.target) return;
                    const bothChild = c.source.startsWith(CHILD_PREFIX) && c.target.startsWith(CHILD_PREFIX);
                    const bothDevice = !c.source.startsWith('portal:') && !c.target.startsWith('portal:') && !c.source.startsWith(CHILD_PREFIX) && !c.target.startsWith(CHILD_PREFIX);
                    if (bothChild && activeMapId !== null) {
                        // Manual overview link between two child-map nodes (GitHub #9).
                        createMapLink.mutate({
                            mapId: activeMapId,
                            a_map_id: childMapId(c.source), b_map_id: childMapId(c.target),
                            a_handle: c.sourceHandle ?? null, b_handle: c.targetHandle ?? null,
                        });
                    } else if (bothDevice) {
                        // Remember the exact handles dragged so the link attaches where the operator
                        // started/stopped, not the auto-floating side.
                        setPending({ aDeviceId: Number(c.source), bDeviceId: Number(c.target), aHandle: c.sourceHandle ?? null, bHandle: c.targetHandle ?? null });
                    }
                }}
                onReconnect={(oldEdge, conn) => {
                    // Drag a link's end onto a different side of a card to pin it there. Only a
                    // side change on the SAME two ends is a "move"; dropping onto another card is
                    // ignored (that would be a rebind). Pins are honoured when Auto-attach is off.
                    if (!canDrag || !conn.source || !conn.target) return;
                    if (oldEdge.type === 'util') {
                        const l = intraLinks.find((x) => String(x.id) === String(oldEdge.id));
                        if (!l || String(l.a_device_id) !== conn.source || String(l.b_device_id) !== conn.target) return;
                        updateLink.mutate({
                            id: l.id,
                            a_device_id: l.a_device_id, a_interface_id: l.a_interface_id ?? null,
                            b_device_id: l.b_device_id, b_interface_id: l.b_interface_id ?? null,
                            bw_ab_mbps: l.bw_ab_mbps ?? null, bw_ba_mbps: l.bw_ba_mbps ?? null,
                            a_handle: conn.sourceHandle ?? null, b_handle: conn.targetHandle ?? null,
                        });
                    } else if (oldEdge.type === 'mapLink' && activeMapId !== null) {
                        const id = Number(String(oldEdge.id).replace('maplink:', ''));
                        const ml = mapLinks.find((x) => x.id === id);
                        if (!ml || childNodeId(ml.a_map_id) !== conn.source || childNodeId(ml.b_map_id) !== conn.target) return;
                        updateMapLink.mutate({ mapId: activeMapId, mapLinkId: id, a_handle: conn.sourceHandle ?? null, b_handle: conn.targetHandle ?? null });
                    }
                }}
                // Hovering a device link's wire shows its hover card (the label reports its own hover).
                // Not while placing a grid: the card would sit over the spot being picked.
                onEdgeMouseEnter={(e, edge) => !gridPlace && edge.type === 'util' && setLinkHover({ linkId: Number(edge.id), x: e.clientX, y: e.clientY })}
                onEdgeMouseMove={(e, edge) => !gridPlace && edge.type === 'util' && setLinkHover({ linkId: Number(edge.id), x: e.clientX, y: e.clientY })}
                onEdgeMouseLeave={() => setLinkHover(null)}
                // Anything that moves the map or a card under the pointer drops it.
                onMoveStart={() => setLinkHover(null)}
                onNodeDragStart={() => setLinkHover(null)}
                onEdgeClick={(e, edge) => {
                    setLinkHover(null);
                    if (gridPlace) {
                        void placeGridAt(e.clientX, e.clientY);
                        return;
                    }
                    if (edge.type === 'util') openLink(Number(edge.id));
                    else if (edge.type === 'mapLink') setEditMapLinkId(Number(String(edge.id).replace('maplink:', '')));
                }}
                // Right-click a link: Open (history), Edit, Delete. A drawn link between child maps
                // has no history, and every item on it is a write, so only an admin gets that menu.
                onEdgeContextMenu={(e, edge) => {
                    if (gridPlace) {
                        e.preventDefault();
                        return;
                    }
                    setLinkHover(null);
                    if (edge.type === 'util') {
                        e.preventDefault();
                        setLinkMenu({ kind: 'link', id: Number(edge.id), x: e.clientX, y: e.clientY });
                    } else if (edge.type === 'mapLink' && canDrag) {
                        e.preventDefault();
                        setLinkMenu({ kind: 'maplink', id: Number(String(edge.id).replace('maplink:', '')), x: e.clientX, y: e.clientY });
                    }
                }}
                onNodeClick={(e, node) => {
                    if (gridPlace) {
                        void placeGridAt(e.clientX, e.clientY);
                        return;
                    }
                    if (node.type === 'device') {
                        selectDevice(Number(node.id));
                        setInspectorOpen(true); // surface the inspector sheet on phones/tablets
                    }
                }}
                // Right-click a device card -> open its page (everyone), its tools (Winbox, SSH, HTTP/S,
                // trace, upgrade) when it has an IP and, for an admin, edit and manage it in place
                // (GitHub #45): parent, remove from this map, delete. Selecting it first makes the
                // menu's target unambiguous (focus ring + the inspector follows along). Portals,
                // child maps and notes get their own menus; images keep the browser's own menu.
                onNodeContextMenu={(e, node) => {
                    if (gridPlace) {
                        e.preventDefault(); // placing a grid: no menus until it's placed or cancelled
                        return;
                    }
                    // An inter-map portal: go to its map (everyone), or reset a saved position so it
                    // follows its device again (admin, not during playback). Nothing to offer when its
                    // far end is on no map and the user can't move it.
                    if (node.type === 'portal') {
                        const il = interMapLinks.find((x) => `portal:${x.id}` === node.id);
                        if (!il || (il.remote_map_id == null && !canDrag)) return;
                        e.preventDefault();
                        setPortalMenu({ linkId: il.id, x: e.clientX, y: e.clientY });
                        return;
                    }
                    // A child map on an overview: go to it, or (admin) take it off this overview.
                    if (node.type === 'childmap') {
                        e.preventDefault();
                        setChildMenu({ mapId: childMapId(node.id), x: e.clientX, y: e.clientY });
                        return;
                    }
                    // Text being edited in a note, or a link in one: the browser's own menu, for
                    // spelling, paste, "copy link" and the like.
                    if (keepsBrowserMenu(e.target)) return;
                    // A note: copy / duplicate / delete. Right-clicking one of several selected
                    // notes acts on all of them; otherwise it becomes the selection first, so the
                    // target is plain to see.
                    if (node.type === 'note') {
                        if (!canDrag || activeMapId === null) return;
                        e.preventDefault();
                        const selected = nodes.filter((n) => n.type === 'note' && n.selected).map((n) => noteId(n.id));
                        const ids = node.selected && selected.length > 1 ? selected : [noteId(node.id)];
                        if (!node.selected) setNodes((nds) => nds.map((n) => (n.id === node.id ? { ...n, selected: true } : n.selected ? { ...n, selected: false } : n)));
                        setNoteMenu({ ids, x: e.clientX, y: e.clientY });
                        return;
                    }
                    // A device: everyone gets Open; the rest of the menu is admin-only (see below).
                    if (node.type !== 'device') return;
                    e.preventDefault();
                    selectDevice(Number(node.id));
                    // Right-clicking a card inside a multi-selection keeps the selection and offers
                    // to edit them all; a card outside it gets the single-device menu as before.
                    const selection = node.selected ? selectedDevices.map((n) => Number(n.id)) : [];
                    setNodeMenu({ deviceId: Number(node.id), x: e.clientX, y: e.clientY, selectionIds: selection.length >= 2 ? selection : undefined });
                }}
                // Right-click a box (shift-drag) selection: React Flow lays a rectangle over the
                // selected cards, so the node menu above never fires. Any device in it gets the
                // device menu (for the card under the pointer, editing them all); notes alone get
                // the note menu, acting on every selected note.
                onSelectionContextMenu={(e, selected) => {
                    if (gridPlace) {
                        e.preventDefault(); // placing a grid: no menus until it's placed or cancelled
                        return;
                    }
                    const devs = selected.filter((n) => n.type === 'device');
                    if (devs.length > 0) {
                        e.preventDefault();
                        const under = document
                            .elementsFromPoint(e.clientX, e.clientY)
                            .map((el) => el.closest('.react-flow__node')?.getAttribute('data-id'))
                            .find((id) => id != null && devs.some((d) => d.id === id));
                        const deviceId = Number(under ?? devs[0].id);
                        selectDevice(deviceId);
                        const ids = devs.map((n) => Number(n.id));
                        setNodeMenu({ deviceId, x: e.clientX, y: e.clientY, selectionIds: ids.length >= 2 ? ids : undefined });
                        return;
                    }
                    const noteIds = selected.filter((n) => n.type === 'note').map((n) => noteId(n.id));
                    if (noteIds.length === 0 || !canDrag || activeMapId === null) return;
                    e.preventDefault();
                    setNoteMenu({ ids: noteIds, x: e.clientX, y: e.clientY });
                }}
                // Click the empty canvas to deselect - the inspector then shows the map tools.
                onPaneClick={(e) => (gridPlace ? void placeGridAt(e.clientX, e.clientY) : selectDevice(null))}
                // Right-click the empty canvas: paste what was copied (from any map) or add a note,
                // right where the click was. Not while placing a grid.
                onPaneContextMenu={(e) => {
                    if (gridPlace) {
                        e.preventDefault();
                        return;
                    }
                    if (!canDrag || activeMapId === null) return;
                    e.preventDefault();
                    setPaneMenu({ x: e.clientX, y: e.clientY, at: screenToFlowPosition({ x: e.clientX, y: e.clientY }) });
                }}
                // Drag a device from the palette (inspector) onto the map to place it there.
                onDragOver={(e) => {
                    if (e.dataTransfer.types.includes('application/mymate-device')) {
                        e.preventDefault();
                        e.dataTransfer.dropEffect = 'move';
                    }
                }}
                onDrop={(e) => {
                    e.preventDefault();
                    if (!isAdmin || activeMapId === null) return;
                    const deviceId = Number(e.dataTransfer.getData('application/mymate-device'));
                    if (!deviceId) return;
                    const pos = screenToFlowPosition({ x: e.clientX, y: e.clientY });
                    // Position rides along with the add, so there's no follow-up save to race the refetch.
                    // Not selected: that would swap the sidebar away from Map tools after every drop.
                    addToMap.mutate({ mapId: activeMapId, deviceId, x: pos.x, y: pos.y }, { onSuccess: () => flashPlacedDevice(deviceId) });
                }}
                fitView
                fitViewOptions={{ padding: fitPad }}
                // React Flow's default minZoom is 0.5 - far too tight to fit a large map (dozens of
                // 200px nodes), so fitView would clamp and land zoomed into a corner, especially on
                // a phone. Allow it to zoom right out so the whole topology fits on any screen.
                minZoom={0.1}
                snapToGrid
                snapGrid={[gridSize, gridSize]}
                colorMode={theme === 'light' ? 'light' : 'dark'}
            >
                {/* Layered "blueprint" grid - a coarse major grid over a fine minor grid, both
                    very faint. Reads as an instrument/graph-paper backdrop rather than the stock
                    React Flow dot field, and gives the canvas depth against the mesh glow. */}
                {/* High contrast: no faint grid lines, a clearly visible dot grid instead. */}
                {/* Standard contrast is a flat canvas (per the Normal Dark / Normal Light designs): no grid. */}
                {/* Operator dot grid - one dot per snap point. React Flow centres each dot half a gap
                    off the origin by default; offset = radius puts it exactly on the multiples of
                    the gap, i.e. where a card's top-left corner snaps to. Replaces the
                    high-contrast dots below rather than stacking two dot fields. */}
                {showGrid ? (
                    <Background
                        id="snap"
                        variant={BackgroundVariant.Dots}
                        gap={gridSize}
                        size={1.5}
                        offset={0.75}
                        color={gridColor}
                    />
                ) : highContrast && (
                    <Background
                        id="minor"
                        variant={BackgroundVariant.Dots}
                        gap={28}
                        size={1.5}
                        color={theme === 'light' ? '#d6d6d6' : '#3d3d3d'}
                    />
                )}
                {gridPreview.length > 0 && (
                    <ViewportPortal>
                        {gridPreview.map((b) => (
                            <div
                                key={b.id}
                                aria-hidden
                                className="pointer-events-none absolute rounded-[1.25rem] border-2 border-dashed border-emerald-400/70 bg-emerald-400/[0.06]"
                                style={{ transform: `translate(${b.x}px, ${b.y}px)`, width: b.w, height: b.h }}
                            />
                        ))}
                    </ViewportPortal>
                )}
                {/* Custom background image (GitHub #37) - self-contained layer + its admin panel. */}
                <MapBackground mapId={activeMapId} />
                <MapControls />
                <MiniMap
                    pannable
                    zoomable
                    className="mm-minimap !hidden !rounded-xl !bg-white/[0.03] !ring-1 !ring-white/10 lg:!block"
                    maskColor={theme === 'light' ? 'rgba(255,255,255,0.6)' : 'rgba(0,0,0,0.6)'}
                    nodeColor={(n) =>
                        highContrast && n.selected
                            ? theme === 'light' ? '#000000' : '#ffffff'
                            : miniColor[(n.data as { status?: DeviceStatus }).status ?? 'unknown'] ?? miniColor.unknown
                    }
                />
            </ReactFlow>
            </div>

            {/* Toolbar - one flex row so the two clusters wrap onto a second line instead of
                overlapping when they don\'t both fit (e.g. the search pill expanded on focus).
                Two independently `absolute`-positioned corners used to paint over each other
                here since neither knew the other\'s width. */}
            <div ref={setToolbarEl} data-map-keys className="mm-toolbar absolute inset-x-0 top-0 z-10 flex flex-col items-start gap-2.5 border-b border-white/10 bg-surface px-4 py-3.5">
                <div className="flex flex-wrap items-center gap-2">
                    {/* Below lg: one overflow button holding every map tool, at the start of the first
                        row (the tools row below is hidden then), so the toolbar takes one row fewer. */}
                    <div ref={toolsMenuAnchor} className="relative lg:hidden">
                        <button
                            onClick={() => setToolsMenu((o) => !o)}
                            title="Map tools"
                            className="flex items-center justify-center rounded-full bg-white/5 p-2 text-white/75 ring-1 ring-white/10 backdrop-blur-xl transition-colors hover:bg-white/10 hover:text-white active:scale-[0.98]"
                        >
                            <DotsThreeVertical weight="bold" className="h-4 w-4" />
                        </button>
                        {toolsMenu && (
                            <>
                                <div className="fixed inset-0 z-10" onClick={() => setToolsMenu(false)} />
                                {/* Opens rightward: below lg the toolbar stacks its rows flush left, so this button sits
                                    at the window's left edge and a right-anchored panel would run off-screen. */}
                                <div style={{ maxHeight: toolsMenuMaxH }} className="animate-rise absolute left-0 top-full z-20 mt-2 w-52 overflow-y-auto overscroll-contain rounded-2xl bg-surface/95 p-1.5 shadow-[0_20px_60px_-15px_rgba(0,0,0,0.9)] ring-1 ring-white/10 backdrop-blur-xl">
                                    <p className="px-2.5 pb-1 pt-1 text-[10px] uppercase tracking-wide text-white/30">Links</p>
                                    <div className="flex gap-1 px-1 pb-1.5">
                                        <button onClick={() => { setEdgeStyle('curved'); setToolsMenu(false); }} className={`flex flex-1 items-center justify-center gap-1.5 rounded-lg px-2 py-1.5 text-xs ${edgeStyle === 'curved' ? 'bg-white/10 text-emerald-300' : 'text-white/70 hover:bg-white/5'}`}>
                                            <WaveSine weight="bold" className="h-4 w-4" /> Curved
                                        </button>
                                        <button onClick={() => { setEdgeStyle('straight'); setToolsMenu(false); }} className={`flex flex-1 items-center justify-center gap-1.5 rounded-lg px-2 py-1.5 text-xs ${edgeStyle === 'straight' ? 'bg-white/10 text-emerald-300' : 'text-white/70 hover:bg-white/5'}`}>
                                            <LineSegment weight="bold" className="h-4 w-4" /> Straight
                                        </button>
                                    </div>
                                    <div className="flex gap-1 px-1 pb-1.5">
                                        <button onClick={() => { setEdgeAttach('auto'); setToolsMenu(false); }} className={`flex flex-1 items-center justify-center gap-1.5 rounded-lg px-2 py-1.5 text-xs ${edgeAttach === 'auto' ? 'bg-white/10 text-emerald-300' : 'text-white/70 hover:bg-white/5'}`}>
                                            <MagnetStraight weight="bold" className="h-4 w-4" /> Auto
                                        </button>
                                        <button onClick={() => { setEdgeAttach('fixed'); setToolsMenu(false); }} className={`flex flex-1 items-center justify-center gap-1.5 rounded-lg px-2 py-1.5 text-xs ${edgeAttach === 'fixed' ? 'bg-white/10 text-emerald-300' : 'text-white/70 hover:bg-white/5'}`}>
                                            <PushPin weight="bold" className="h-4 w-4" /> Pinned
                                        </button>
                                    </div>
                                    {PORTALS_TOGGLE_ALLOWED && (
                                        <div className="flex gap-1 px-1 pb-1.5">
                                            <button onClick={() => { setPortalsShown(!portalsShown); setToolsMenu(false); }} aria-pressed={portalsShown} className={`flex flex-1 items-center justify-center gap-1.5 rounded-lg px-2 py-1.5 text-xs ${portalsShown ? 'bg-white/10 text-emerald-300' : 'text-white/70 hover:bg-white/5'}`}>
                                                <DoorOpen weight="bold" className="h-4 w-4" /> Portals
                                            </button>
                                        </div>
                                    )}
                                    <div className="flex gap-1 px-1 pb-1.5">
                                        <button onClick={() => { setMapGrid(!showGrid); setToolsMenu(false); }} aria-pressed={showGrid} className={`flex flex-1 items-center justify-center gap-1.5 rounded-lg px-2 py-1.5 text-xs ${showGrid ? 'bg-white/10 text-emerald-300' : 'text-white/70 hover:bg-white/5'}`}>
                                            <DotsNine weight="bold" className="h-4 w-4" /> Dot grid
                                        </button>
                                    </div>
                                    {isAdmin && (
                                        <>
                                            <div className="my-1 h-px bg-white/10" />
                                            <button onClick={() => { setDeviceDialog({}); setToolsMenu(false); }} className="flex w-full items-center gap-2.5 rounded-xl px-2.5 py-1.5 text-left text-xs text-white/80 transition-colors hover:bg-white/10">
                                                <Plus weight="bold" className="h-4 w-4 text-emerald-300" /> Add device
                                            </button>
                                            <button onClick={() => { setDeviceDialog({ defaults: { name: 'Internet', mgmt_ip: '1.1.1.1', device_type: 'internet', poll_method: 'none' } }); setToolsMenu(false); }} className="flex w-full items-center gap-2.5 rounded-xl px-2.5 py-1.5 text-left text-xs text-white/80 transition-colors hover:bg-white/10">
                                                <Globe weight="light" className="h-4 w-4 text-sky-300" /> Add internet object
                                            </button>
                                            <button onClick={() => { setDeviceDialog({ defaults: { name: 'Switch', mgmt_ip: '', device_type: 'switch', poll_method: 'none' } }); setToolsMenu(false); }} className="flex w-full items-center gap-2.5 rounded-xl px-2.5 py-1.5 text-left text-xs text-white/80 transition-colors hover:bg-white/10">
                                                <Cube weight="light" className="h-4 w-4 text-amber-300" /> Add static object
                                            </button>
                                            <div className="my-1 h-px bg-white/10" />
                                            <p className="px-2.5 pb-1 pt-1 text-[10px] uppercase tracking-wide text-white/30">Auto-layout</p>
                                            {LAYOUTS.map(({ kind, label, Icon, iconClass }) => (
                                                <button key={kind} onClick={() => runLayout(kind)} className={`flex w-full items-center gap-2.5 rounded-xl px-2.5 py-1.5 text-left text-xs transition-colors hover:bg-white/10 ${layoutKind === kind ? 'text-emerald-300' : 'text-white/75'}`}>
                                                    <Icon weight="light" className={`h-4 w-4 ${iconClass ?? ''}`} />
                                                    <span className="flex-1">{label}</span>
                                                </button>
                                            ))}
                                            <button onClick={() => { removeOverlaps(); setToolsMenu(false); }} className="flex w-full items-center gap-2.5 rounded-xl px-2.5 py-1.5 text-left text-xs text-white/75 transition-colors hover:bg-white/10">
                                                <ArrowsOutCardinal weight="light" className="h-4 w-4" /> Remove overlaps
                                            </button>
                                            {/* Always listed, as in the desktop Tidy menu: options that need more
                                                devices selected are greyed out, with a hint saying how many. */}
                                            <div className="my-1 h-px bg-white/10" />
                                            <p className="px-2.5 pb-1 pt-1 text-[10px] uppercase tracking-wide text-white/30">Align and Distribute</p>
                                            {!canAlign && <p className="px-2.5 pb-1 text-[11px] text-white/40">Select two or more devices (Ctrl/⌘-click or Shift-drag)</p>}
                                            {canAlign && selectedDevices.length < 3 && <p className="px-2.5 pb-1 text-[11px] text-white/40">Distribute needs three or more</p>}
                                            {ALIGNS.map(({ kind, Icon }) => (
                                                <button key={kind} onClick={() => alignSelected(kind)} disabled={!alignable(kind) || captureSnapshot.isPending} className="flex w-full items-center gap-2.5 rounded-xl px-2.5 py-1.5 text-left text-xs text-white/75 transition-colors hover:bg-white/10 disabled:pointer-events-none disabled:opacity-40">
                                                    <Icon weight="light" className="h-4 w-4" /> {ALIGN_LABEL[kind]}
                                                </button>
                                            ))}
                                            <button onClick={openGridArrange} disabled={!canAlign || captureSnapshot.isPending} className="flex w-full items-center gap-2.5 rounded-xl px-2.5 py-1.5 text-left text-xs text-white/75 transition-colors hover:bg-white/10 disabled:pointer-events-none disabled:opacity-40">
                                                <GridFour weight="light" className="h-4 w-4" /> Arrange in grid…
                                            </button>
                                            {snapshotCount > 0 && (
                                                <button onClick={undoLayout} disabled={undoLayoutMut.isPending} className="flex w-full items-center gap-2.5 rounded-xl px-2.5 py-1.5 text-left text-xs text-white/75 transition-colors hover:bg-white/10 disabled:opacity-40">
                                                    <ArrowCounterClockwise weight="bold" className="h-4 w-4 text-emerald-300" /> Undo tidy
                                                </button>
                                            )}
                                        </>
                                    )}
                                </div>
                            </>
                        )}
                    </div>
                    <MapBreadcrumb />
                    <MapSwitcher />
                    <PlaybackBadge pb={play.pb} />
                    <span className="pointer-events-none hidden rounded-full bg-surface/80 px-3 py-1.5 font-mono text-[11px] tabular-nums text-white/50 ring-1 ring-white/10 backdrop-blur-xl sm:inline-block">
                        {mapDevices.length} nodes - {intraLinks.length} links
                    </span>
                    {childDeviceLinks.length > 0 && (
                        <button
                            onClick={() => setShowChildLinks((v) => !v)}
                            title="Show the real device links that cross between the maps on this overview"
                            className={`flex items-center gap-1.5 rounded-full px-3 py-1.5 text-[11px] font-medium ring-1 backdrop-blur-xl transition-colors ${
                                showChildLinks
                                    ? 'bg-white/10 text-emerald-300 ring-white/15'
                                    : 'bg-surface/80 text-white/55 ring-white/10 hover:text-white/85'
                            }`}
                        >
                            <LineSegment weight="bold" className="h-3.5 w-3.5" />
                            <span className="hidden md:inline">Cross-map links</span>
                        </button>
                    )}
                    <MapSearch devices={mapDevices} onSelect={focusDevice} />
                </div>
                {/* The tools row, lg and up only. Below lg it's hidden outright (not just emptied,
                    or the column's gap would still leave a strip) and the tools live in the
                    overflow menu at the start of the first row. */}
                <div className="hidden flex-wrap items-center gap-2 lg:flex">
                    {/* Desktop / tablet: the tool clusters inline. */}
                    <div className="hidden items-center gap-2 lg:flex">
                    {/* High contrast draws the two toggles below as one segmented group; `contents` keeps them separate otherwise. */}
                    <div className="mm-seg contents">
                    {/* Curved / straight link geometry. */}
                    <div className="flex items-center gap-0.5 rounded-full bg-white/5 p-0.5 ring-1 ring-white/10 backdrop-blur-xl">
                        <button onClick={() => setEdgeStyle('curved')} title="Curved links" className={edgeBtn(edgeStyle === 'curved')}>
                            <WaveSine weight="bold" className="h-4 w-4" />
                        </button>
                        <button onClick={() => setEdgeStyle('straight')} title="Straight links" className={edgeBtn(edgeStyle === 'straight')}>
                            <LineSegment weight="bold" className="h-4 w-4" />
                        </button>
                    </div>
                    {/* Auto-attach: 'auto' floats each link end to the side facing the other card (tidies
                        as cards move); 'fixed' keeps ends where they were dragged, so you can pin them. */}
                    <div className="flex items-center gap-0.5 rounded-full bg-white/5 p-0.5 ring-1 ring-white/10 backdrop-blur-xl">
                        <button onClick={() => setEdgeAttach('auto')} title="Auto-attach links to the facing side" className={edgeBtn(edgeAttach === 'auto')}>
                            <MagnetStraight weight="bold" className="h-4 w-4" />
                        </button>
                        <button onClick={() => setEdgeAttach('fixed')} title="Keep links pinned to the side you dragged them to" className={edgeBtn(edgeAttach === 'fixed')}>
                            <PushPin weight="bold" className="h-4 w-4" />
                        </button>
                    </div>
                    </div>
                    {/* Inter-map portals on/off, one door button like the dot grid (lit while shown). The starting
                        state is MYMATE_MAP_PORTALS_DEFAULT; MYMATE_MAP_PORTALS_TOGGLE=false removes this control. */}
                    {PORTALS_TOGGLE_ALLOWED && (
                        <div className="flex items-center rounded-full bg-white/5 p-0.5 ring-1 ring-white/10 backdrop-blur-xl">
                            <button
                                onClick={() => setPortalsShown(!portalsShown)}
                                title={portalsShown ? 'Hide portals to other maps' : 'Show portals to other maps'}
                                aria-label="Portals to other maps"
                                aria-pressed={portalsShown}
                                className={edgeBtn(portalsShown)}
                            >
                                <DoorOpen weight="bold" className="h-4 w-4" />
                            </button>
                        </div>
                    )}
                    {/* Dot grid on/off - spacing matches the snap grid (Settings > Theme sets size + colour). */}
                    <div className="flex items-center rounded-full bg-white/5 p-0.5 ring-1 ring-white/10 backdrop-blur-xl">
                        <button
                            onClick={() => setMapGrid(!showGrid)}
                            title={showGrid ? 'Hide the dot grid' : `Show the dot grid (${gridSize}px, the snap grid)`}
                            aria-pressed={showGrid}
                            className={edgeBtn(showGrid)}
                        >
                            <DotsNine weight="bold" className="h-4 w-4" />
                        </button>
                    </div>
                    {/* OSPF cost label size/colour - only when this map carries OSPF costs (GitHub #22). */}
                    {hasOspfCost && <OspfCostControl />}
                    {isAdmin && (
                        <div className="mm-addbar flex items-center gap-0.5 rounded-full bg-white/5 p-0.5 ring-1 ring-white/10 backdrop-blur-xl">
                            <button
                                onClick={() => setDeviceDialog({})}
                                title="Add a device to this map"
                                className="flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-medium text-white/75 transition-colors duration-300 ease-fluid hover:bg-white/10 hover:text-white active:scale-[0.98]"
                            >
                                <Plus weight="bold" className="h-4 w-4 text-emerald-300" />
                                <span className="hidden sm:inline">Add device</span>
                            </button>
                            <button
                                onClick={() => setDeviceDialog({ defaults: { name: 'Internet', mgmt_ip: '1.1.1.1', device_type: 'internet', poll_method: 'none' } })}
                                title="Add a generic internet / upstream object - link a device's uplink interface back to it"
                                className="flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-medium text-white/75 transition-colors duration-300 ease-fluid hover:bg-white/10 hover:text-white active:scale-[0.98]"
                            >
                                <Globe weight="light" className="h-4 w-4 text-sky-300" />
                                <span className="hidden md:inline">Internet</span>
                            </button>
                            <button
                                onClick={() => setDeviceDialog({ defaults: { name: 'Switch', mgmt_ip: '', device_type: 'switch', poll_method: 'none' } })}
                                title="Add a static object with no IP (a dumb switch, patch panel...) - drawn and linked to, never polled"
                                className="flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-medium text-white/75 transition-colors duration-300 ease-fluid hover:bg-white/10 hover:text-white active:scale-[0.98]"
                            >
                                <Cube weight="light" className="h-4 w-4 text-amber-300" />
                                <span className="hidden md:inline">Static</span>
                            </button>
                            <button
                                onClick={() => setAddChildMap(true)}
                                title="Place another map as a node on this overview, then link them"
                                className="flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-medium text-white/75 transition-colors duration-300 ease-fluid hover:bg-white/10 hover:text-white active:scale-[0.98]"
                            >
                                <TreeStructure weight="light" className="h-4 w-4 text-indigo-300" />
                                <span className="hidden md:inline">Add map</span>
                            </button>
                            <button
                                onClick={() => {
                                    if (activeMapId === null) return;
                                    const pos = screenToFlowPosition({ x: window.innerWidth / 2, y: window.innerHeight / 2 });
                                    createMapNote.mutate({ mapId: activeMapId, text: 'New note', x: pos.x, y: pos.y });
                                }}
                                title="Add a free-text note / label to this map"
                                className="flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-medium text-white/75 transition-colors duration-300 ease-fluid hover:bg-white/10 hover:text-white active:scale-[0.98]"
                            >
                                <Note weight="light" className="h-4 w-4 text-amber-300" />
                                <span className="hidden md:inline">Add note</span>
                            </button>
                            <button
                                onClick={() => setAddImage(true)}
                                title="Place a picture on this map - a logo, a legend, a photo"
                                className="flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-medium text-white/75 transition-colors duration-300 ease-fluid hover:bg-white/10 hover:text-white active:scale-[0.98]"
                            >
                                <ImageSquare weight="light" className="h-4 w-4 text-sky-300" />
                                <span className="hidden md:inline">Add image</span>
                            </button>
                        </div>
                    )}
                    {isAdmin && snapshotCount > 0 && (
                        <button
                            onClick={undoLayout}
                            disabled={undoLayoutMut.isPending}
                            title={`Undo the last tidy (${snapshotCount} step${snapshotCount === 1 ? '' : 's'} available)`}
                            className="group flex items-center gap-2 rounded-full bg-white/5 px-3 py-1.5 text-xs font-medium text-white/75 ring-1 ring-white/10 backdrop-blur-xl transition-all duration-300 ease-fluid hover:bg-white/10 hover:text-white active:scale-[0.98] disabled:opacity-40"
                        >
                            <ArrowCounterClockwise weight="bold" className="h-4 w-4 text-emerald-300" />
                            <span className="hidden sm:inline">Undo tidy{snapshotCount > 1 ? ` (${snapshotCount})` : ''}</span>
                        </button>
                    )}
                    {isAdmin && (
                    <div className="relative">
                        <button
                            onClick={() => setLayoutMenu((o) => !o)}
                            className="group flex items-center gap-2 rounded-full bg-white/5 px-3 py-1.5 text-xs font-medium text-white/75 ring-1 ring-white/10 backdrop-blur-xl transition-all duration-300 ease-fluid hover:bg-white/10 hover:text-white active:scale-[0.98]"
                        >
                            <TreeStructure weight="light" className="h-4 w-4 text-emerald-300" />
                            <span className="hidden sm:inline">Tidy layout</span>
                            <CaretDown weight="bold" className={`h-3 w-3 transition-transform duration-300 ease-fluid ${layoutMenu ? 'rotate-180' : ''}`} />
                        </button>
                        {layoutMenu && (
                            <>
                                {/* Click-away - closes the menu on any outside click. */}
                                <div className="fixed inset-0 z-10" onClick={() => setLayoutMenu(false)} />
                                <div className="animate-rise absolute right-0 top-full z-20 mt-2 w-56 rounded-2xl bg-surface/95 p-1.5 shadow-[0_20px_60px_-15px_rgba(0,0,0,0.9)] ring-1 ring-white/10 backdrop-blur-xl">
                                    <p className="px-2.5 pb-1 pt-1 text-[10px] uppercase tracking-wide text-white/30">Auto-layout</p>
                                    {LAYOUTS.map(({ kind, label, Icon, iconClass }) => (
                                        <button
                                            key={kind}
                                            onClick={() => runLayout(kind)}
                                            className={`flex w-full items-center gap-2.5 rounded-xl px-2.5 py-1.5 text-left text-xs transition-colors duration-200 ease-fluid hover:bg-white/10 ${
                                                layoutKind === kind ? 'text-emerald-300' : 'text-white/75'
                                            }`}
                                        >
                                            <Icon weight="light" className={`h-4 w-4 ${iconClass ?? ''}`} />
                                            <span className="flex-1">{label}</span>
                                            {layoutKind === kind && <span className="h-1.5 w-1.5 rounded-full bg-emerald-400" />}
                                        </button>
                                    ))}
                                    <div className="my-1 h-px bg-white/10" />
                                    <button
                                        onClick={removeOverlaps}
                                        className="flex w-full items-center gap-2.5 rounded-xl px-2.5 py-1.5 text-left text-xs text-white/75 transition-colors duration-200 ease-fluid hover:bg-white/10"
                                    >
                                        <ArrowsOutCardinal weight="light" className="h-4 w-4" />
                                        <span className="flex-1">Remove overlaps</span>
                                    </button>
                                    <div className="my-1 h-px bg-white/10" />
                                    <p className="px-2.5 pb-1 pt-1 text-[10px] uppercase tracking-wide text-white/30">Align and Distribute</p>
                                    {!canAlign && <p className="px-2.5 pb-1 text-[11px] text-white/40">Select two or more devices (Ctrl/⌘-click or Shift-drag)</p>}
                                    {canAlign && selectedDevices.length < 3 && <p className="px-2.5 pb-1 text-[11px] text-white/40">Distribute needs three or more</p>}
                                    {ALIGNS.map(({ kind, Icon }) => (
                                        <button
                                            key={kind}
                                            onClick={() => alignSelected(kind)}
                                            disabled={!alignable(kind) || captureSnapshot.isPending}
                                            className="flex w-full items-center gap-2.5 rounded-xl px-2.5 py-1.5 text-left text-xs text-white/75 transition-colors duration-200 ease-fluid hover:bg-white/10 disabled:pointer-events-none disabled:opacity-40"
                                        >
                                            <Icon weight="light" className="h-4 w-4" />
                                            <span className="flex-1">{ALIGN_LABEL[kind]}</span>
                                        </button>
                                    ))}
                                    <button
                                        onClick={openGridArrange}
                                        disabled={!canAlign || captureSnapshot.isPending}
                                        className="flex w-full items-center gap-2.5 rounded-xl px-2.5 py-1.5 text-left text-xs text-white/75 transition-colors duration-200 ease-fluid hover:bg-white/10 disabled:pointer-events-none disabled:opacity-40"
                                    >
                                        <GridFour weight="light" className="h-4 w-4" />
                                        <span className="flex-1">Arrange in grid…</span>
                                    </button>
                                </div>
                            </>
                        )}
                    </div>
                    )}
                    </div>
                </div>
            </div>

            {/* Arrange in grid, placement step: the next click on the map sets the top-left corner. */}
            {gridPlace && (
                <div className="absolute left-1/2 z-20 flex -translate-x-1/2 items-center gap-3 rounded-full bg-surface/95 py-1.5 pl-4 pr-1.5 text-xs text-white/80 shadow-[0_20px_60px_-15px_rgba(0,0,0,0.9)] ring-1 ring-emerald-400/30 backdrop-blur-xl" style={{ top: toolbarH + 12 }} role="status">
                    <GridFour weight="light" className="h-4 w-4 shrink-0 text-emerald-300" />
                    <span>
                        Click where the grid's top-left corner should go
                        <span className="hidden text-white/40 sm:inline"> · Esc to cancel</span>
                    </span>
                    <button onClick={cancelGridPlace} className="rounded-full px-3 py-1 font-medium text-white/60 ring-1 ring-white/10 transition-colors hover:bg-white/10 hover:text-white">
                        Cancel
                    </button>
                </div>
            )}
            {gridDialog && (
                <GridArrangeDialog count={selectedDevices.length} snap={gridSize} onArrange={startGridPlace} onClose={() => setGridDialog(false)} />
            )}

            {play.pb.active && <PlaybackBar pb={play.pb} inset="left-16 right-4" deviceName={(id) => devices?.find((d) => d.id === id)?.name ?? `device ${id}`} />}

            {/* Open the inspector sheet on phones/tablets (it\'s off-canvas there). At lg+ the
                inspector is a permanent column, so this is hidden. */}
            <button
                onClick={() => setInspectorOpen(true)}
                className="absolute bottom-4 left-1/2 z-10 flex -translate-x-1/2 items-center gap-2 rounded-full bg-white/5 px-4 py-2 text-xs font-medium text-white/80 ring-1 ring-white/10 backdrop-blur-xl transition-all duration-300 ease-fluid hover:bg-white/10 hover:text-white active:scale-[0.98] lg:hidden"
            >
                <Info weight="light" className="h-4 w-4 text-emerald-300" />
                Details
            </button>

            {!isLoading && mapDevices.length === 0 && childMaps.length === 0 && mapNotes.length === 0 && (
                <div className="pointer-events-none absolute inset-0 grid place-items-center">
                    <div className="max-w-xs text-center">
                        <p className="text-sm font-medium text-white/70">Nothing on this map yet</p>
                        <p className="mt-1 text-xs text-white/40">
                            Add a device, place existing ones from the device inspector, or add a map for a top-level overview.
                        </p>
                    </div>
                </div>
            )}

            {pending && devices && <LinkBinderDialog pending={pending} devices={devices} onClose={() => setPending(null)} />}

            {/* Right-click device management (GitHub #45). The device is resolved live by id, so a
                menu left open over a device that has just gone simply closes itself. */}
            {portalMenu !== null &&
                (() => {
                    // Looked up live, like the device menu: a portal that has just gone closes it.
                    const il = interMapLinks.find((x) => x.id === portalMenu.linkId);
                    if (!il || activeMapId === null) return null;
                    const mapId = activeMapId;
                    return (
                        <MapPortalMenu
                            deviceName={il.remote_device_name ?? 'device'}
                            mapName={il.remote_map_name ?? 'other map'}
                            pinned={il.portal_x != null && il.portal_y != null}
                            x={portalMenu.x}
                            y={portalMenu.y}
                            onOpenMap={il.remote_map_id != null ? () => setActiveMap(il.remote_map_id) : null}
                            onReset={canDrag ? () => resetPortal.mutate({ mapId, linkId: il.id }) : undefined}
                            onClose={() => setPortalMenu(null)}
                        />
                    );
                })()}
            {nodeMenu !== null &&
                (() => {
                    const d = (devices ?? []).find((x) => x.id === nodeMenu.deviceId);
                    if (!d) return null;
                    return (
                        <MapNodeMenu
                            device={d}
                            x={nodeMenu.x}
                            y={nodeMenu.y}
                            isAdmin={isAdmin}
                            onThisMap={memberSet.has(d.id)}
                            onTrace={() => setTraceDeviceId(d.id)}
                            onUpgrade={() => setUpgradeDeviceId(d.id)}
                            onOpen={(newTab) => openDevice(d.id, newTab)}
                            // Everything below Open is a write: an admin's, and not during playback.
                            onEdit={canDrag ? () => setEditDeviceId(d.id) : undefined}
                            onSetParent={isAdmin ? () => setParentForId(d.id) : undefined}
                            onClearParent={
                                isAdmin
                                    ? () =>
                                          updateDevice.mutate(
                                              { id: d.id, parent_device_id: null },
                                              { onError: () => pushToast({ title: 'Couldn\'t clear the parent', tone: 'down' }) },
                                          )
                                    : undefined
                            }
                            onRemoveFromMap={
                                isAdmin
                                    ? () => {
                                          if (activeMapId === null) return;
                                          // A whole selection loses its layout here, so that one asks first; one device goes straight off.
                                          if (nodeMenu.selectionIds) setRemoveIds(nodeMenu.selectionIds);
                                          else removeFromMap.mutate({ mapId: activeMapId, deviceId: d.id });
                                      }
                                    : undefined
                            }
                            // A multi-selection deletes all of them, through the one dialog for a selection.
                            onDelete={isAdmin ? () => (nodeMenu.selectionIds ? planDelete('delete', nodeMenu.selectionIds) : setDeleteDeviceId(d.id)) : undefined}
                            onClose={() => setNodeMenu(null)}
                            selectionCount={nodeMenu.selectionIds?.length ?? 0}
                            onBulkEdit={canDrag ? () => nodeMenu.selectionIds && setBulkEditIds(nodeMenu.selectionIds) : undefined}
                            // Copy / paste / clone are writes (or lead to one): admin only, and not
                            // while looking at the past in history playback.
                            onCopyAttribute={
                                canDrag
                                    ? (kind) => copyDeviceAttribute(d, kind) && pushToast({ title: `Copied ${d.name}'s ${ATTRIBUTE_LABEL[kind]}`, tone: 'info' })
                                    : undefined
                            }
                            clip={canDrag ? attributeClip : null}
                            onPasteAttribute={() => {
                                if (!attributeClip) return;
                                const ids = nodeMenu.selectionIds ?? [d.id];
                                if (ids.length >= 2) setConfirmPaste({ clip: attributeClip, ids });
                                else pasteAttribute(attributeClip, ids);
                            }}
                            onClearAttribute={canDrag ? clearDeviceAttributeClip : undefined}
                            onAddToMap={
                                isAdmin
                                    ? () => {
                                          const ids = nodeMenu.selectionIds ?? [d.id];
                                          // Where each card sits right now (a fresh drag may not be saved yet), else its saved spot.
                                          const live = new Map(nodes.filter((n) => n.type === 'device').map((n) => [Number(n.id), n.position]));
                                          const list = ids.map((id) => {
                                              const p = live.get(id) ?? posById[id] ?? { x: 0, y: 0 };
                                              return { deviceId: id, x: p.x, y: p.y };
                                          });
                                          setAddToOtherMap({ devices: list, title: ids.length === 1 ? d.name : `${ids.length} devices` });
                                      }
                                    : undefined
                            }
                            onCloneDevice={
                                canDrag
                                    ? () => {
                                          // Just right of the source card (its measured width + a gap), same row.
                                          const src = nodes.find((n) => n.type === 'device' && n.id === String(d.id));
                                          const near = src ? { x: src.position.x + (src.measured?.width ?? 200) + 48, y: src.position.y } : undefined;
                                          setDeviceDialog({ defaults: cloneDefaults(d), near });
                                      }
                                    : undefined
                            }
                        />
                    );
                })()}

            {/* Edit every selected device card at once - from the node menu on a multi-selection. */}
            {bulkEditIds !== null && <BulkEditDevicesDialog deviceIds={bulkEditIds} onClose={() => setBulkEditIds(null)} />}
            {/* E or Edit device... on one device: the same editor as the inspector's "Edit device options". */}
            {editDeviceId !== null && devices?.some((d) => d.id === editDeviceId) && (
                <DeviceDialog mode="edit" device={devices.find((d) => d.id === editDeviceId)!} onClose={() => setEditDeviceId(null)} />
            )}
            {/* Backspace / Delete on a selection: one confirmation counting each kind. */}
            {deletePlan !== null && <DeleteSelectionDialog plan={deletePlan} onClose={() => setDeletePlan(null)} />}

            {/* Right-click a link: a device link opens its history or editor, or is deleted; a drawn
                link between child maps can be edited or deleted. Looked up live, so a link that has
                just gone closes the menu. */}
            {linkMenu !== null &&
                (() => {
                    if (linkMenu.kind === 'link') {
                        const l = (links ?? []).find((x) => x.id === linkMenu.id);
                        if (!l) return null;
                        const name = (id: number) => (devices ?? []).find((d) => d.id === id)?.name ?? 'device';
                        return (
                            <CanvasMenu
                                x={linkMenu.x}
                                y={linkMenu.y}
                                heading={`${name(l.a_device_id)} ⟷ ${name(l.b_device_id)}`}
                                subheading="Link"
                                onClose={() => setLinkMenu(null)}
                                items={[
                                    { key: 'open', label: 'Link history', icon: <ClockCounterClockwise weight="light" className="h-4 w-4 text-sky-300" />, shortcut: keyHint('open'), onSelect: () => openLink(l.id) },
                                    ...(canDrag
                                        ? [
                                              { key: 'edit', label: 'Edit link...', icon: <PencilSimple weight="light" className="h-4 w-4 text-amber-300" />, shortcut: keyHint('edit'), onSelect: () => openLink(l.id, 'edit') },
                                              'divider' as const,
                                              { key: 'delete', label: 'Delete link...', icon: <TrashSimple weight="light" className="h-4 w-4" />, danger: true, shortcut: keyHint('delete'), onSelect: () => setDeleteLinkId(l.id) },
                                          ]
                                        : []),
                                ]}
                            />
                        );
                    }
                    const ml = mapLinks.find((x) => x.id === linkMenu.id);
                    if (!ml) return null;
                    return (
                        <CanvasMenu
                            x={linkMenu.x}
                            y={linkMenu.y}
                            heading={ml.label || 'Link between maps'}
                            onClose={() => setLinkMenu(null)}
                            items={[
                                { key: 'edit', label: 'Edit link...', icon: <PencilSimple weight="light" className="h-4 w-4 text-amber-300" />, shortcut: keyHint('edit'), onSelect: () => setEditMapLinkId(ml.id) },
                                'divider',
                                { key: 'delete', label: 'Delete link...', icon: <TrashSimple weight="light" className="h-4 w-4" />, danger: true, shortcut: keyHint('delete'), onSelect: () => setDeleteMapLinkId(ml.id) },
                            ]}
                        />
                    );
                })()}

            {/* Right-click a child map on an overview: go to it, or (admin) take it off this overview. */}
            {childMenu !== null &&
                (() => {
                    const c = childMaps.find((x) => x.id === childMenu.mapId);
                    if (!c) return null;
                    return (
                        <CanvasMenu
                            x={childMenu.x}
                            y={childMenu.y}
                            heading={c.name}
                            subheading={c.device_count === 1 ? '1 device' : `${c.device_count} devices`}
                            onClose={() => setChildMenu(null)}
                            items={[
                                { key: 'open', label: `Go to ${c.name}`, icon: <ArrowSquareOut weight="light" className="h-4 w-4 text-indigo-300" />, shortcut: keyHint('open'), onSelect: () => openMap(c.id, c.name) },
                                ...(isAdmin
                                    ? [
                                          'divider' as const,
                                          { key: 'detach', label: 'Remove from this overview...', icon: <LinkBreak weight="light" className="h-4 w-4" />, danger: true, onSelect: () => setDetachChildId(c.id) },
                                      ]
                                    : []),
                            ]}
                        />
                    );
                })()}
            {/* Right-click a note (or several selected): copy, duplicate, delete. */}
            {noteMenu !== null &&
                (() => {
                    const n = noteMenu.ids.length;
                    const first = n === 1 ? noteHeading(mapNotes.find((x) => x.id === noteMenu.ids[0])?.text) : '';
                    return (
                        <CanvasMenu
                            x={noteMenu.x}
                            y={noteMenu.y}
                            heading={n === 1 ? first || 'Note' : `${n} notes`}
                            onClose={() => setNoteMenu(null)}
                            items={[
                                { key: 'copy', label: 'Copy', icon: <Copy weight="light" className="h-4 w-4 text-sky-300" />, shortcut: shortcut('C'), onSelect: () => noteClip.copy(noteMenu.ids) },
                                { key: 'duplicate', label: 'Duplicate', icon: <CopySimple weight="light" className="h-4 w-4 text-emerald-300" />, shortcut: shortcut('D'), onSelect: () => noteClip.duplicate(noteMenu.ids) },
                                // Edit is one note at a time - and the way in for a note that is
                                // all link, which leaves nowhere to double-click.
                                ...(n === 1
                                    ? [{
                                          key: 'edit',
                                          label: 'Edit',
                                          icon: <PencilSimple weight="light" className="h-4 w-4 text-amber-300" />,
                                          shortcut: keyHint('edit'),
                                          title: 'Edit the text (or double-click the note)',
                                          onSelect: () => {
                                              const id = noteNodeId(noteMenu.ids[0]);
                                              setNodes((nds) => nds.map((x) => (x.id === id ? { ...x, data: { ...x.data, editRequest: Date.now() } } : x)));
                                          },
                                      }]
                                    : []),
                                'divider',
                                { key: 'delete', label: n === 1 ? 'Delete note' : `Delete ${n} notes`, icon: <TrashSimple weight="light" className="h-4 w-4" />, danger: true, shortcut: keyHint('delete'), onSelect: () => setConfirmDeleteNoteIds(noteMenu.ids) },
                            ]}
                        />
                    );
                })()}

            {/* Deleting notes asks first, as deleting a device does. */}
            {confirmDeleteNoteIds !== null &&
                (() => {
                    const n = confirmDeleteNoteIds.length;
                    const heading = n === 1 ? noteHeading(mapNotes.find((x) => x.id === confirmDeleteNoteIds[0])?.text) : '';
                    const first = heading.length > 60 ? `${heading.slice(0, 60).trimEnd()}...` : heading;
                    return (
                        <ConfirmDialog
                            title={n === 1 ? 'Delete note' : `Delete ${n} notes`}
                            icon={<TrashSimple weight="light" className="h-5 w-5" />}
                            message={
                                n === 1 ? (
                                    <>
                                        Delete {first ? <span className="font-semibold text-white/85">"{first}"</span> : 'this note'} from this map? This can't be undone.
                                    </>
                                ) : (
                                    <>Delete the {n} selected notes from this map? This can't be undone.</>
                                )
                            }
                            confirmLabel={n === 1 ? 'Delete note' : `Delete ${n} notes`}
                            tone="danger"
                            onConfirm={() => {
                                noteClip.remove(confirmDeleteNoteIds);
                                setConfirmDeleteNoteIds(null);
                            }}
                            onClose={() => setConfirmDeleteNoteIds(null)}
                        />
                    );
                })()}

            {/* Right-click the empty canvas: paste here (from this map or another), or add a note. */}
            {paneMenu !== null &&
                (() => {
                    const count = noteClip.clipboard?.items.length ?? 0;
                    return (
                        <CanvasMenu
                            x={paneMenu.x}
                            y={paneMenu.y}
                            onClose={() => setPaneMenu(null)}
                            items={[
                                {
                                    key: 'paste',
                                    label: count > 1 ? `Paste ${count} notes` : 'Paste note',
                                    icon: <ClipboardText weight="light" className="h-4 w-4 text-sky-300" />,
                                    shortcut: shortcut('V'),
                                    disabled: count === 0,
                                    title: count === 0 ? 'Copy a note first - right-click it, or select it and press ' + shortcut('C') : undefined,
                                    onSelect: () => noteClip.pasteAt(paneMenu.at),
                                },
                                {
                                    key: 'add-note',
                                    label: 'Add note here',
                                    icon: <Note weight="light" className="h-4 w-4 text-amber-300" />,
                                    onSelect: () => activeMapId !== null && createMapNote.mutate({ mapId: activeMapId, text: 'New note', x: paneMenu.at.x, y: paneMenu.at.y }),
                                },
                            ]}
                        />
                    );
                })()}

            {/* Take a whole selection off this map, after a confirmation. */}
            {removeIds !== null && activeMapId !== null && (
                <ConfirmDialog
                    title={`Remove ${removeIds.length} devices from this map?`}
                    icon={<EyeSlash weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            They come off this map only: they stay monitored, keep their links and history, and stay on any other maps.
                            Their arrangement here is lost - add them back and they'll need placing again.
                        </>
                    }
                    confirmLabel="Remove from map"
                    busy={removeManyFromMap.isPending}
                    onConfirm={() =>
                        removeManyFromMap.mutate(
                            { mapId: activeMapId, deviceIds: removeIds },
                            {
                                onSuccess: ({ removed, failed }) => {
                                    setRemoveIds(null);
                                    if (selectedDeviceId !== null && removeIds.includes(selectedDeviceId)) selectDevice(null);
                                    const what = (n: number) => (n === 1 ? '1 device' : `${n} devices`);
                                    pushToast(
                                        failed > 0
                                            ? { title: `Couldn't remove ${what(failed)}`, detail: removed > 0 ? `${what(removed)} removed.` : undefined, tone: 'down' }
                                            : { title: `Removed ${what(removed)} from this map`, tone: 'info' },
                                    );
                                },
                                onError: () => {
                                    setRemoveIds(null);
                                    pushToast({ title: 'Couldn\'t remove the devices', tone: 'down' });
                                },
                            },
                        )
                    }
                    onClose={() => setRemoveIds(null)}
                />
            )}

            {/* Paste a copied attribute onto a selection, after a confirmation. */}
            {confirmPaste !== null && (
                <ConfirmDialog
                    title={`Paste ${ATTRIBUTE_LABEL[confirmPaste.clip.kind]} onto ${confirmPaste.ids.length} devices?`}
                    icon={<ClipboardText weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            The {ATTRIBUTE_LABEL[confirmPaste.clip.kind]} copied from <span className="font-semibold text-white/85">{confirmPaste.clip.fromName}</span> replaces
                            the current one on all {confirmPaste.ids.length} selected devices. If any of them can't take it, nothing changes.
                        </>
                    }
                    confirmLabel={`Paste onto ${confirmPaste.ids.length} devices`}
                    onConfirm={() => {
                        pasteAttribute(confirmPaste.clip, confirmPaste.ids);
                        setConfirmPaste(null);
                    }}
                    onClose={() => setConfirmPaste(null)}
                />
            )}

            {/* Put the right-clicked device (or the selection) on another map as well. */}
            {addToOtherMap !== null && activeMapId !== null && (
                <AddToMapDialog currentMapId={activeMapId} devices={addToOtherMap.devices} title={addToOtherMap.title} onClose={() => setAddToOtherMap(null)} />
            )}

            {/* Re-home a device onto its real uplink - from the node menu or the inspector. */}
            {parentForId !== null && devices?.some((d) => d.id === parentForId) && (
                <SetParentDialog device={devices.find((d) => d.id === parentForId)!} onClose={() => setParentForId(null)} />
            )}

            {/* Delete the device outright - the destructive twin of "Remove from this map". */}
            {deleteDeviceId !== null && devices?.some((d) => d.id === deleteDeviceId) && (
                <DeleteDeviceDialog device={devices.find((d) => d.id === deleteDeviceId)!} onClose={() => setDeleteDeviceId(null)} />
            )}

            {/* Node menu > Trace: the inspector's live MTR to the device's mgmt IP. The run stops
                when this closes. */}
            {traceDeviceId !== null &&
                (() => {
                    const d = devices?.find((x) => x.id === traceDeviceId);
                    if (!d?.mgmt_ip) return null;
                    return <TraceModal deviceId={d.id} deviceName={d.name} targetIp={d.mgmt_ip} onClose={() => setTraceDeviceId(null)} />;
                })()}

            {/* Node menu > Upgrade: same confirmation and job as the inspector's button. */}
            {upgradeDeviceId !== null &&
                (() => {
                    const d = devices?.find((x) => x.id === upgradeDeviceId);
                    if (!d) return null;
                    return (
                        <ConfirmDialog
                            title="Upgrade RouterOS"
                            message={
                                <>
                                    Upgrade <span className="font-semibold text-white/85">{d.name}</span>? It downloads the latest RouterOS and reboots the
                                    device.
                                </>
                            }
                            confirmLabel="Upgrade"
                            busy={upgrade.isPending}
                            onConfirm={() =>
                                upgrade.mutate(
                                    { deviceIds: [d.id] },
                                    {
                                        onSuccess: () => pushToast({ title: `${d.name}: upgrade queued`, detail: 'Downloading + rebooting', tone: 'info' }),
                                        onError: () => pushToast({ title: `${d.name}: couldn't queue upgrade`, tone: 'down' }),
                                        onSettled: () => setUpgradeDeviceId(null),
                                    },
                                )
                            }
                            onClose={() => setUpgradeDeviceId(null)}
                        />
                    );
                })()}

            {/* Add a device (or a generic internet object) straight onto this map: create it, then
                drop it at the current viewport centre and select it. The dialog creates with
                place_on_map:false, so this is the ONE placement (no stray copy on the default map);
                with the box unticked the device is selected but stays off every map. */}
            {deviceDialog && (
                <DeviceDialog
                    mode="create"
                    defaults={deviceDialog.defaults}
                    onClose={() => setDeviceDialog(null)}
                    onCreated={(d: Device, placeOnMap: boolean) => {
                        if (activeMapId === null) return;
                        if (!placeOnMap) {
                            selectDevice(d.id); // inspector offers "Add to this map" if they change their mind
                            return;
                        }
                        const pos = deviceDialog.near ?? screenToFlowPosition({ x: window.innerWidth / 2, y: window.innerHeight / 2 });
                        addToMap.mutate({ mapId: activeMapId, deviceId: d.id, x: pos.x, y: pos.y }, { onSuccess: () => selectDevice(d.id) });
                    }}
                />
            )}

            {/* Hover a device link -> the two devices, the port on each end, and the load each way. */}
            {linkHover && !historyLinkId && !nodeMenu && !noteMenu && !paneMenu && !linkMenu && !gridPlace && (() => {
                const link = links?.find((l) => l.id === linkHover.linkId);
                if (!link) return null;
                const dev = (id: number) => devices?.find((d) => d.id === id);
                const live = edges.find((e) => e.id === String(link.id))?.data as LinkLive | undefined;
                return <LinkTooltip key={link.id} hover={linkHover} link={link} a={endOf(dev(link.a_device_id))} b={endOf(dev(link.b_device_id))} live={live} />;
            })()}

            {/* Single-click an edge -> history + an Edit tab to re-bind either end. */}
            {historyLinkId !== null && devices && links?.some((l) => l.id === historyLinkId) && (
                <LinkHistoryDialog
                    key={`${historyLinkId}-${historyTab}`}
                    link={links.find((l) => l.id === historyLinkId)!}
                    devices={devices}
                    defaultTab={historyTab}
                    onClose={() => setHistoryLinkId(null)}
                />
            )}

            {/* ✕ on an edge -> confirm, then remove the link. */}
            {deleteLinkId !== null &&
                (() => {
                    const l = (links ?? []).find((x) => x.id === deleteLinkId);
                    const aN = devices?.find((d) => d.id === l?.a_device_id)?.name ?? 'a device';
                    const bN = devices?.find((d) => d.id === l?.b_device_id)?.name ?? 'another';
                    return (
                        <ConfirmDialog
                            title="Remove link"
                            icon={<LinkBreak weight="light" className="h-5 w-5" />}
                            message={
                                <>
                                    Remove the link between <span className="font-semibold text-white/85">{aN}</span> and{' '}
                                    <span className="font-semibold text-white/85">{bN}</span>? The devices stay - only this connection is removed.
                                </>
                            }
                            confirmLabel="Remove link"
                            tone="danger"
                            busy={deleteLink.isPending}
                            onConfirm={() =>
                                deleteLink.mutate(deleteLinkId, {
                                    onSuccess: () => setDeleteLinkId(null),
                                    onError: () => {
                                        pushToast({ title: 'Couldn\'t remove the link', tone: 'down' });
                                        setDeleteLinkId(null);
                                    },
                                })
                            }
                            onClose={() => setDeleteLinkId(null)}
                        />
                    );
                })()}

            {/* Place a map as a node on this overview (GitHub #9). */}
            {addImage && activeMapId !== null && (
                <ImageLibraryDialog
                    title="Add an image to this map"
                    onClose={() => setAddImage(false)}
                    onPick={(asset) => {
                        const pos = screenToFlowPosition({ x: window.innerWidth / 2, y: window.innerHeight / 2 });
                        const width = Math.min(240, Math.max(32, asset.width));
                        createMapImage.mutate({ mapId: activeMapId, image_asset_id: asset.id, x: pos.x - width / 2, y: pos.y, width });
                        setAddImage(false);
                    }}
                />
            )}
            {addChildMap && activeMapId !== null && (
                <AddChildMapDialog mapId={activeMapId} onClose={() => setAddChildMap(false)} />
            )}

            {/* Click a manual overview link -> set its medium + label. */}
            {editMapLinkId !== null && activeMapId !== null && mapLinks.some((ml) => ml.id === editMapLinkId) && (
                <MapLinkEditor mapId={activeMapId} link={mapLinks.find((ml) => ml.id === editMapLinkId)!} onClose={() => setEditMapLinkId(null)} />
            )}

            {/* Remove a child-map node from this canvas (the map + its devices stay). */}
            {detachChildId !== null && activeMapId !== null && (
                <ConfirmDialog
                    title="Remove map from overview"
                    icon={<LinkBreak weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Remove <span className="font-semibold text-white/85">{childMaps.find((c) => c.id === detachChildId)?.name ?? 'this map'}</span>{' '}
                            from this overview? The map and its devices stay - only its node and any links to it here are removed.
                        </>
                    }
                    confirmLabel="Remove"
                    tone="danger"
                    busy={removeChildMap.isPending}
                    onConfirm={() =>
                        removeChildMap.mutate(
                            { mapId: activeMapId, childMapId: detachChildId },
                            { onSuccess: () => setDetachChildId(null), onError: () => setDetachChildId(null) },
                        )
                    }
                    onClose={() => setDetachChildId(null)}
                />
            )}

            {/* ✕ on a manual map-link -> confirm, then remove it. */}
            {deleteMapLinkId !== null && activeMapId !== null && (
                <ConfirmDialog
                    title="Remove link"
                    icon={<LinkBreak weight="light" className="h-5 w-5" />}
                    message={<>Remove this overview link? The maps it connects stay - only the drawn link is removed.</>}
                    confirmLabel="Remove link"
                    tone="danger"
                    busy={deleteMapLink.isPending}
                    onConfirm={() =>
                        deleteMapLink.mutate(
                            { mapId: activeMapId, mapLinkId: deleteMapLinkId },
                            { onSuccess: () => setDeleteMapLinkId(null), onError: () => setDeleteMapLinkId(null) },
                        )
                    }
                    onClose={() => setDeleteMapLinkId(null)}
                />
            )}
        </>
    );
}
