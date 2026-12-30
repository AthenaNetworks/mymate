import { memo, useCallback, useEffect, useMemo, useRef, useState, type FocusEvent } from 'react';
import { MiniMap, Panel, ReactFlow, ReactFlowProvider, useReactFlow, useStore, ViewportPortal, type Node, type NodeProps } from '@xyflow/react';
import '@xyflow/react/dist/style.css';
import { CornersOut, Minus, Plus, WarningCircle } from '@phosphor-icons/react';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { useTheme } from '../../../lib/theme';
import type { CheckedDevice, CheckResult, Scope } from '../api/topologies';
import { GAP_Y, H, INDENT, layout, W, type Box } from '../lib/diagram';
import { placeOf, rememberPlace, type Step } from '../lib/scope';
import { buildTree, countBehind, downLegs, extraLinks, extraText, nodeName, type TreeNode } from '../lib/tree';
import { useDeviceMenu } from './DeviceMenu';
import { DeviceCard, LineCard } from './HoverCards';
import { FindDevice } from './FindDevice';
import { ExtraIcon, ResultPill } from './ResultPill';

/** The line to a device's place: how sure that place is, and whether it's what's recorded. */
function lineLook(d: CheckedDevice): { cls: string; dash?: string } {
    // One that's meant to differ is still drawn where it was found.
    if (d.result === 'wrong' || d.result === 'intended') return { cls: 'stroke-emerald-400' };
    if (d.result === 'confirmed') return { cls: 'stroke-white/35' };
    if (d.result === 'incomplete') return { cls: 'stroke-amber-400' };
    return d.result === 'unverified' || d.result === 'dismissed' ? { cls: 'stroke-white/35', dash: '5 5' } : { cls: 'stroke-white/35' };
}

const KEY: { cls: string; dash?: string; text: string }[] = [
    { cls: 'stroke-white/35', text: 'Verified, or confirmed by hand' },
    { cls: 'stroke-emerald-400', text: 'Found, but recorded elsewhere' },
    { cls: 'stroke-amber-400', text: 'Incomplete' },
    { cls: 'stroke-rose-400', dash: '5 5', text: 'Where the selected device is recorded, but not found' },
    { cls: 'stroke-white/35', dash: '5 5', text: "Can't verify, or dismissed" },
];
const LEG: (typeof KEY)[number] = { cls: 'stroke-sky-400', text: "The selected device's second MLAG leg" };

const MINI: Record<CheckResult, string> = { top: '#64748b', verified: '#34d399', wrong: '#fb7185', incomplete: '#fbbf24', unverified: '#64748b', confirmed: '#38bdf8', intended: '#38bdf8', dismissed: '#64748b' };

const FIT = { padding: 0.08, maxZoom: 1 };
/** How far one arrow press pans, in screen pixels: as on the maps. */
const PAN = 80;

type TopoNode = Node<{ box: Box; on: boolean; open: boolean }, 'topo'>;

const DeviceBox = memo(function DeviceBox({ data: { box: b, on, open } }: NodeProps<TopoNode>) {
    const d = b.node.device;
    const port = !b.node.group && b.up && d.found?.device.id === b.up.node.device.id ? d.found.port : null;
    return (
        <>
            {port && (
                <span className={`pointer-events-none absolute truncate font-mono text-[11px] text-white/70 ${b.stacked ? '-top-[17px] left-0 max-w-[170px]' : '-top-[22px] left-1/2 max-w-[84px] translate-x-1.5'}`}>{port}</span>
            )}
            <button
                type="button"
                aria-expanded={b.node.group ? open : undefined}
                className={`flex h-full w-full cursor-pointer flex-col items-start justify-center gap-1 rounded-xl bg-surface-2 px-2.5 text-left ring-1 transition ${on ? 'ring-2 ring-emerald-400' : 'ring-white/15 hover:ring-white/50 focus-visible:ring-2 focus-visible:ring-white/70'}`}
            >
                <span className="flex w-full min-w-0 items-center gap-2">
                    <DeviceTypeBadge type={d.device_type} className="h-5 w-8" />
                    <span className="truncate text-[13px] font-semibold text-white">{nodeName(b.node)}</span>
                </span>
                {!b.node.group && <span className="w-full truncate font-mono text-xs text-white/80">{d.mgmt_ip ?? 'No IP'}</span>}
                <span className="flex items-center gap-2">
                    <ResultPill device={d} />
                    {!b.node.group && extraLinks(d).length > 0 && <ExtraIcon className="h-3.5 w-3.5 text-amber-300" label={extraText(d)} />}
                    {!b.node.group && downLegs(d).length > 0 && <WarningCircle weight="bold" className="h-3.5 w-3.5 text-amber-300" aria-label="MLAG leg down" />}
                </span>
            </button>
        </>
    );
});

const nodeTypes = { topo: DeviceBox };

type Hover = { kind: 'device' | 'line'; key: string; at: DOMRect };

interface Props {
    devices: CheckedDevice[];
    selected: number | null;
    onSelect: (id: number | null) => void;
    scope: Scope;
    trail: Step[];
    /** A device to open on, centred: "Show on diagram" in the tables. */
    focus?: number | null;
}

/** The network as found, drawn as boxes and lines. Selecting a wrong device also draws where it's recorded. */
export function TopologyDiagram(props: Props) {
    return (
        <ReactFlowProvider>
            <Diagram {...props} />
        </ReactFlowProvider>
    );
}

/** The folded run a device is hidden in, if it is. */
function runOf(boxes: Box[], id: number): string | undefined {
    return boxes.some((b) => b.node.key === String(id)) ? undefined : boxes.find((b) => b.node.group?.some((d) => d.id === id))?.node.key;
}

function Diagram({ devices, selected, onSelect, scope, trail, focus = null }: Props) {
    const theme = useTheme();
    const { fitView, getViewport, setCenter, setViewport, zoomIn, zoomOut } = useReactFlow();
    const pane = useRef<HTMLDivElement>(null);
    const [start] = useState(() => placeOf(scope));
    const [open, setOpen] = useState<ReadonlySet<string>>(() => {
        const was = start?.open ?? new Set<string>();
        const run = focus === null ? undefined : runOf(layout(buildTree(devices, was)), focus);
        return run ? new Set(was).add(run) : was;
    });
    const boxes = useMemo(() => layout(buildTree(devices, open)), [devices, open]);
    const byKey = useMemo(() => new Map(boxes.map((b) => [b.node.key, b])), [boxes]);
    const nodes = useMemo<TopoNode[]>(
        () => boxes.map((b) => ({
            id: b.node.key,
            type: 'topo',
            position: { x: b.x, y: b.y },
            width: W,
            height: H,
            data: { box: b, on: !b.node.group && b.node.device.id === selected, open: open.has(b.node.key) },
        })),
        [boxes, selected, open],
    );
    const behind = useMemo(() => countBehind(devices), [devices]);

    const [hover, setHover] = useState<Hover | null>(null);
    const menu = useDeviceMenu({ devices, scope, trail, view: 'diagram' });
    const pointer = useRef<{ x: number; y: number } | null>(null);

    // The card for whatever is under the pointer (a touch has none: a tap opens the side panel).
    const look = useCallback(() => {
        const p = pointer.current;
        const el = p && document.elementFromPoint(p.x, p.y);
        const hit = el && pane.current?.contains(el) ? el.closest<HTMLElement>('.react-flow__node, [data-line]') : null;
        const line = hit?.getAttribute('data-line');
        const key = line ?? hit?.getAttribute('data-id');
        if (!hit || !key) return setHover(null);
        // Beside the card itself, or beside the pointer on a line: a line can be as long as the screen.
        setHover({ kind: line ? 'line' : 'device', key, at: line ? new DOMRect(p!.x, p!.y, 0, 0) : hit.getBoundingClientRect() });
    }, []);

    // The diagram's keys, as on the maps: + - 0 and the arrows, and Esc to clear the selection.
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            const at = document.activeElement;
            if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || (at !== document.body && !pane.current?.contains(at))) return;
            if (document.querySelector('[role=dialog], [role=menu]')) return;
            const pan = { ArrowLeft: [PAN, 0], ArrowRight: [-PAN, 0], ArrowUp: [0, PAN], ArrowDown: [0, -PAN] }[e.key];
            if (e.key === '+' || e.key === '=') void zoomIn({ duration: 200 });
            else if (e.key === '-' || e.key === '_') void zoomOut({ duration: 200 });
            else if (e.key === '0') void fitView({ ...FIT, duration: 400 });
            else if (e.key === 'Escape') onSelect(null);
            else if (pan) {
                const v = getViewport();
                void setViewport({ x: v.x + pan[0], y: v.y + pan[1], zoom: v.zoom }, { duration: e.repeat ? 0 : 120 });
            } else return;
            e.preventDefault();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [fitView, getViewport, setViewport, zoomIn, zoomOut, onSelect]);

    // Opening the side panel narrows the diagram: keep the selected device in sight.
    const paneWidth = useStore((s) => s.width);
    const selectedBox = selected !== null ? byKey.get(String(selected)) : undefined;
    const keep = useRef(selectedBox);
    keep.current = selectedBox;
    const reveal = useCallback((b: Box) => {
        const box = pane.current?.getBoundingClientRect();
        if (!box) return;
        const v = getViewport();
        const [left, top] = [b.x * v.zoom + v.x, b.y * v.zoom + v.y];
        const shift = (from: number, size: number, room: number) => (from < 16 ? 16 - from : from + size > room - 16 ? room - 16 - from - size : 0);
        const [dx, dy] = [shift(left, W * v.zoom, box.width), shift(top, H * v.zoom, box.height)];
        if (dx || dy) void setViewport({ x: v.x + dx, y: v.y + dy, zoom: v.zoom }, { duration: 200 });
    }, [getViewport, setViewport]);
    // A device picked in the search is centred instead, close enough to read.
    const [found, setFound] = useState(() => (focus === null ? null : { id: focus, until: Date.now() + 800 }));
    useEffect(() => {
        const b = keep.current;
        if (!b || paneWidth === 0) return;
        if (found?.id === b.node.device.id && Date.now() < found.until) {
            void setCenter(b.x + W / 2, b.y + H / 2, { zoom: Math.max(1, getViewport().zoom), duration: 400 });
        } else {
            reveal(b);
        }
    }, [selected, paneWidth, found, reveal, setCenter, getViewport]);
    const find = (id: number) => {
        // It may be inside a folded run.
        const run = runOf(boxes, id);
        if (run) setOpen(new Set(open).add(run));
        // Selecting it opens the side panel, which narrows the diagram a moment later: centre again then.
        setFound({ id, until: Date.now() + 800 });
        onSelect(id);
    };

    // Tabbing through the devices: bring each into view, and show its card as hovering does.
    const onFocus = (e: FocusEvent) => {
        const el = (e.target as HTMLElement).closest<HTMLElement>('.react-flow__node');
        const b = el && byKey.get(el.getAttribute('data-id') ?? '');
        if (!b || !(e.target as HTMLElement).matches(':focus-visible')) return;
        reveal(b);
        window.setTimeout(() => {
            if (el.contains(document.activeElement)) setHover({ kind: 'device', key: b.node.key, at: el.getBoundingClientRect() });
        }, 230);
    };

    const press = (n: TreeNode) => {
        if (!n.group) return onSelect(n.device.id);
        const next = new Set(open);
        if (!next.delete(n.key)) next.add(n.key);
        setOpen(next);
        setHover(null);
    };
    const save = useCallback(() => rememberPlace(scope, { viewport: getViewport(), open }), [scope, getViewport, open]);
    useEffect(save, [save]);

    const hovered = hover && !menu.busy ? byKey.get(hover.key) : undefined;
    const limit = selected !== null && pane.current ? pane.current.getBoundingClientRect().right : window.innerWidth;

    return (
        <div className="flex h-full min-h-[420px] flex-col gap-3">
            <ul className="flex flex-wrap gap-x-5 gap-y-1 text-xs text-white/70">
                {(devices.some((d) => (d.found?.legs.length ?? 0) > 1) ? [...KEY, LEG] : KEY).map((k) => (
                    <li key={k.text} className="flex items-center gap-2">
                        <svg width="26" height="4" aria-hidden="true"><line x1="0" y1="2" x2="26" y2="2" strokeWidth="2" strokeDasharray={k.dash} className={k.cls} /></svg>
                        {k.text}
                    </li>
                ))}
            </ul>
            <div
                ref={pane}
                role="region"
                aria-label="Topology diagram"
                className="relative min-h-0 flex-1 overflow-hidden rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]"
                onPointerMove={(e) => {
                    if (e.pointerType === 'touch' || e.buttons !== 0) return;
                    pointer.current = { x: e.clientX, y: e.clientY };
                    look();
                }}
                onPointerLeave={() => { pointer.current = null; setHover(null); }}
                onFocus={onFocus}
                onBlur={() => setHover(null)}
            >
                <ReactFlow
                    className="!absolute inset-0"
                    nodes={nodes}
                    edges={[]}
                    nodeTypes={nodeTypes}
                    proOptions={{ hideAttribution: true }}
                    // The page only looks: nothing moves, connects or gets deleted.
                    nodesDraggable={false}
                    nodesConnectable={false}
                    nodesFocusable={false}
                    elementsSelectable={false}
                    deleteKeyCode={null}
                    selectionKeyCode={null}
                    onNodeClick={(_, n) => press(n.data.box.node)}
                    onNodeContextMenu={(e, n) => {
                        e.preventDefault();
                        if (n.data.box.node.group) return;
                        setHover(null);
                        menu.open(n.data.box.node.device, e.clientX, e.clientY);
                    }}
                    onPaneClick={() => onSelect(null)}
                    onMoveStart={() => setHover(null)}
                    onMoveEnd={() => { save(); look(); }}
                    fitView={!start && focus === null}
                    fitViewOptions={FIT}
                    defaultViewport={start?.viewport}
                    minZoom={0.1}
                    colorMode={theme === 'light' ? 'light' : 'dark'}
                >
                    <ViewportPortal>
                        <Lines boxes={boxes} byKey={byKey} selected={selected} hovered={hovered && hover?.kind === 'line' ? hovered.node.key : null} />
                    </ViewportPortal>
                    <ZoomPill />
                    <Panel position="bottom-left" className="!mb-4 !ml-3"><FindDevice devices={devices} onFind={find} /></Panel>
                    <MiniMap
                        pannable
                        zoomable
                        className="mm-minimap !hidden !rounded-xl !bg-white/[0.03] !ring-1 !ring-white/10 lg:!block"
                        maskColor={theme === 'light' ? 'rgba(255,255,255,0.6)' : 'rgba(0,0,0,0.6)'}
                        nodeColor={(n) => MINI[(n as TopoNode).data.box.node.device.result]}
                    />
                </ReactFlow>
            </div>
            {hovered && hover && (hover.kind === 'line' && hovered.up ? (
                <LineCard node={hovered.node} up={hovered.up.node.device} at={hover.at} limit={limit} />
            ) : (
                <DeviceCard node={hovered.node} behind={behind.get(hovered.node.device.id) ?? 0} at={hover.at} limit={limit} />
            ))}
            {menu.element}
        </div>
    );
}

/** Zoom and fit, placed and looking like the geo map's (GeoZoomControls). */
function ZoomPill() {
    const { zoomIn, zoomOut, fitView } = useReactFlow();
    const zoom = useStore((s) => Math.round(s.transform[2] * 100));
    const btn = 'grid h-11 w-11 place-items-center text-white/65 transition-colors hover:bg-white/5 hover:text-white active:scale-95 sm:h-8 sm:w-8';
    const rule = <div className="mm-zoom-div mx-2 h-px bg-white/10" />;
    return (
        <Panel position="top-left" className="!m-3">
            <div className="mm-zoom flex flex-col overflow-hidden rounded-full bg-surface/80 shadow-[0_8px_24px_-8px_rgba(0,0,0,0.7)] ring-1 ring-white/10 backdrop-blur-xl">
                <button type="button" onClick={() => void zoomIn({ duration: 200 })} title="Zoom in (+)" aria-label="Zoom in" className={btn}><Plus weight="bold" className="h-4 w-4" /></button>
                {rule}
                <div className="mm-zoom-pct hidden text-center font-mono text-[11px] font-bold tabular-nums">{zoom}%</div>
                <button type="button" onClick={() => void zoomOut({ duration: 200 })} title="Zoom out (-)" aria-label="Zoom out" className={btn}><Minus weight="bold" className="h-4 w-4" /></button>
                {rule}
                <button type="button" onClick={() => void fitView({ ...FIT, duration: 400 })} title="Fit to view (0)" aria-label="Fit to view" className={btn}><CornersOut weight="bold" className="h-4 w-4" /></button>
            </div>
        </Panel>
    );
}

const Lines = memo(function Lines({ boxes, byKey, selected, hovered }: { boxes: Box[]; byKey: Map<string, Box>; selected: number | null; hovered: string | null }) {
    // Several lines share the way out of a parent; the plain ones go under the coloured ones.
    const byColour = useMemo(() => {
        const rank = (b: Box) => (['wrong', 'incomplete', 'intended'].includes(b.node.device.result) ? 1 : 0);
        return [...boxes].sort((a, b) => rank(a) - rank(b));
    }, [boxes]);
    // A column's shared line is plain: only each device's own short line says how it fared.
    const columns = useMemo(() => [...new Map(boxes.filter((b) => b.up && b.stacked).map((b) => [b.up, b])).values()], [boxes]);

    // Where the selected device's wrong record says it is. One at a time: they cross everything.
    const to = selected !== null ? byKey.get(String(selected)) : undefined;
    const d = to?.node.device;
    const said = d?.result !== 'wrong' && d?.result !== 'intended' ? undefined : d.problems.includes('link') ? d.recorded.links[0]?.device?.id : d.problems.includes('parent') ? d.recorded.parent?.id : undefined;
    const from = said !== undefined ? byKey.get(String(said)) : undefined;
    // And the other switch of the MLAG pair it's on, which the tree has no room for.
    const leg = d?.found?.legs.find((l) => l.in_use && l.device.id !== to?.up?.node.device.id);
    const peer = leg && byKey.get(String(leg.device.id));

    return (
        <svg width="1" height="1" className="pointer-events-none absolute left-0 top-0 overflow-visible" fill="none" strokeWidth="2" aria-hidden="true">
            {columns.map((last) => {
                const up = last.up!;
                return <path key={last.node.key} d={`M${up.x + W / 2} ${up.y + H}V${up.y + H + GAP_Y / 2}H${last.x - INDENT / 2}V${last.y + H / 2}`} className="stroke-white/35" />;
            })}
            {byColour.map((b) => {
                if (!b.up) return null;
                const [x1, y1, x2] = [b.up.x + W / 2, b.up.y + H, b.x + W / 2];
                const look = lineLook(b.node.device);
                const mid = y1 + GAP_Y / 2;
                const line = b.stacked ? `M${b.x - INDENT / 2} ${b.y + H / 2}H${b.x}` : `M${x1} ${y1}V${mid}H${x2}V${b.y}`;
                // Only the stretch that's this device's alone answers the pointer.
                const own = b.stacked ? line : x1 === x2 && b.up.node.children.length === 1 ? `M${x1} ${y1}V${b.y}` : `M${x2} ${mid}V${b.y}`;
                return (
                    <g key={b.node.key}>
                        <path d={line} strokeDasharray={look.dash} className={look.cls} />
                        {hovered === b.node.key && <path d={own} strokeWidth="5" className={look.cls} />}
                        <path data-line={b.node.key} d={own} strokeWidth="18" stroke="transparent" style={{ pointerEvents: 'stroke' }} />
                    </g>
                );
            })}
            {peer && to && (
                <path
                    d={`M${peer.x + W / 2 - 30} ${peer.y + H}C${peer.x + W / 2 - 30} ${peer.y + H + 60} ${to.x + W - 48} ${to.y - 60} ${to.x + W - 48} ${to.y}`}
                    strokeDasharray={leg.status === 'down' ? '2 6' : undefined}
                    className={LEG.cls}
                />
            )}
            {from && to && (
                <path
                    d={`M${from.x + W / 2 + 30} ${from.y + H}C${from.x + W / 2 + 30} ${from.y + H + 60} ${to.x + W - 24} ${to.y - 60} ${to.x + W - 24} ${to.y}`}
                    strokeDasharray="5 5"
                    className="stroke-rose-400"
                />
            )}
        </svg>
    );
});
