import {
    BaseEdge,
    EdgeLabelRenderer,
    getBezierPath,
    getStraightPath,
    useInternalNode,
    type EdgeProps,
} from '@xyflow/react';
import { ArrowRight, X } from '@phosphor-icons/react';
import { linkColor, linkWidth } from '../lib/linkColor';
import { getFloatingParams } from '../lib/floatingEdge';
import { ARROW_LENGTH, arrowPath, outward, towards } from '../lib/parentArrow';
import { mediaDash } from '../lib/mediaType';
import { formatMbps } from '../../../lib/formatRate';
import { useContrast } from '../../../lib/theme';
import { useEdgeStyle, useEdgeAttach, useOspfCostSize, useOspfCostColor, type OspfCostSize } from '../../../lib/shellStore';
import type { LinkMediaType } from '../../../types';

export type UtilEdgeData = {
    util: number | null; // higher of in/out across both bound interfaces
    mbps: number | null; // derived load on the busier end (util% x speed)
    abMbps?: number | null; // source -> target throughput (Mbps)
    baMbps?: number | null; // target -> source
    down: boolean; // either endpoint device is down
    effAb?: number | null; // link effective speed (Mbps) - shown as the port/link capacity
    effBa?: number | null; // reverse direction, differs on an asymmetric (radio) link
    aCost?: number | null; // OSPF cost out of each end (directional); shown near that end
    bCost?: number | null;
    mediaType?: LinkMediaType | null; // physical medium - dash pattern only (load keeps the colour)
    hideLabel?: boolean; // drop the centred load/capacity label (geo map "Bandwidth" toggle, GitHub #22)
    onRemove?: () => void; // request deletion of this link (hover the label -> ✕)
    onHover?: (at: { x: number; y: number } | null) => void; // pointer over the label (screen px) - the map's link tooltip
    emphasized?: boolean; // touches the selected device - bring it forward
    dimmed?: boolean; // a device is selected but this link isn't its - push it back
    parentEnd?: 'source' | 'target'; // the link joins a device and its parent, which is this end (Parents toggle)
    parallelIndex?: number; // this link's lane among links between the same two cards (GitHub #9)
    parallelCount?: number;
};

/** Gap between neighbouring parallel links at their widest point (px). */
const PARALLEL_SPACING = 22;

/** Compact link capacity ("1G", "10G", "100M"); null when unknown. */
function speedLabel(mbps: number | null | undefined): string | null {
    if (mbps == null || mbps <= 0) return null;
    return mbps >= 1000 ? `${+(mbps / 1000).toFixed(mbps % 1000 === 0 ? 0 : 1)}G` : `${mbps}M`;
}

/** Capacity + utilisation tail of the label ("/1G 42%"), or the whole thing when there's no rate. */
function capLabel(d: UtilEdgeData, withRate: boolean): string {
    const rate = formatMbps(d.mbps, { compact: true }); // "6.1G", "730M", "12k"
    // Percentage only when a speed is known (util computable); otherwise show the rate
    // alone - never a % or load colour for a speedless link (spec).
    const pct = d.util !== null ? `${d.util.toFixed(d.util < 10 ? 1 : 0)}%` : null;
    // An asymmetric link (a 500/50 radio) shows both speeds, in the same order as the arrows.
    const ab = speedLabel(d.effAb);
    const ba = speedLabel(d.effBa);
    const cap = ab && ba && ab !== ba ? `${ab}/${ba}` : ab;
    if (!withRate) return [cap ? `/${cap}` : null, pct].filter(Boolean).join(' ');
    // Show the link capacity next to the load ("730M/1G 42%") so the port speed is visible.
    const load = cap && rate ? `${rate}/${cap}` : rate || (cap ? `-/${cap}` : null);
    return [load, pct].filter(Boolean).join(' ') || '-';
}

/**
 * One direction's rate with a little arrow pointing the way that traffic travels along the wire.
 * The arrow is rotated to the link's on-screen angle, so "this way 730M, that way 120M" reads right
 * whichever way round the two cards are laid out (GitHub #22: show tx and rx, not just the busier).
 */
function DirRate({ mbps, angle }: { mbps: number | null | undefined; angle: number }) {
    return (
        <span className="flex items-center gap-0.5">
            <ArrowRight weight="bold" className="h-2.5 w-2.5 text-white/50" style={{ transform: `rotate(${angle}deg)` }} />
            {formatMbps(mbps ?? null, { compact: true }) || '-'}
        </span>
    );
}

export function UtilEdge({
    id,
    source,
    target,
    sourceX,
    sourceY,
    targetX,
    targetY,
    sourcePosition,
    targetPosition,
    sourceHandleId,
    targetHandleId,
    data,
    selected,
}: EdgeProps) {
    const d = (data ?? { util: null, mbps: null, down: false }) as UtilEdgeData;
    const edgeStyle = useEdgeStyle(); // curved (default) or straight
    const highContrast = useContrast() === 'high';
    const edgeAttach = useEdgeAttach(); // 'auto' floats every link; 'fixed' honours pinned handles
    const ospfSize = useOspfCostSize(); // OSPF cost badge size (operator pref, GitHub #22)
    const ospfColor = useOspfCostColor();

    // Floating geometry: attach to whichever sides of the two cards face each other
    // (handles live on all four sides) rather than the fixed top/bottom. Falls back to
    // the handle-derived props if a node isn\'t measured yet.
    const sourceNode = useInternalNode(source);
    const targetNode = useInternalNode(target);
    let sx = sourceX,
        sy = sourceY,
        tx = targetX,
        ty = targetY,
        sPos = sourcePosition,
        tPos = targetPosition;
    // In 'auto' attach mode every link floats to whichever sides face each other and re-picks
    // as the cards move. In 'fixed' mode a link that was dragged to a specific side stays there
    // (sourceHandleId/targetHandleId), so we honour React Flow's handle-derived props instead.
    const pinned = edgeAttach === 'fixed' && (Boolean(sourceHandleId) || Boolean(targetHandleId));
    if (!pinned && sourceNode?.measured?.width && targetNode?.measured?.width) {
        const p = getFloatingParams(sourceNode, targetNode);
        sx = p.sx;
        sy = p.sy;
        tx = p.tx;
        ty = p.ty;
        sPos = p.sourcePos;
        tPos = p.targetPos;
    }

    // Both helpers return [path, labelX, labelY]; only the geometry differs, so the
    // colour ramp, width, dash-flow, and label below are identical either way.
    // Several links between the same two cards fan out side by side instead of stacking on one
    // line (GitHub #9). The middle lane (odd counts) keeps the normal path.
    const lane = (d.parallelCount ?? 0) > 1 ? (d.parallelIndex ?? 0) - ((d.parallelCount ?? 1) - 1) / 2 : 0;
    let path: string, labelX: number, labelY: number;
    // A link to a device's parent carries an arrow at the parent's end: work out which way it opens
    // (along the line as it arrives there) and end the wire where the arrowhead starts.
    let arrow: string | null = null;
    const makeRoomForArrow = (straightTo: { x: number; y: number } | null) => {
        if (!d.parentEnd) return;
        const atSource = d.parentEnd === 'source';
        const tip = atSource ? { x: sx, y: sy } : { x: tx, y: ty };
        const back = straightTo ? towards(tip, straightTo) : outward(atSource ? sPos : tPos);
        arrow = arrowPath(tip, back, 9);
        if (atSource) { sx += back.x * ARROW_LENGTH; sy += back.y * ARROW_LENGTH; }
        else { tx += back.x * ARROW_LENGTH; ty += back.y * ARROW_LENGTH; }
    };
    if (lane !== 0) {
        // Bow out along the normal of the pair, oriented by node id so an A->B and a B->A link
        // between the same cards still fan to opposite sides.
        const flip = source < target ? 1 : -1;
        const len = Math.hypot(tx - sx, ty - sy) || 1;
        const nx = (-(ty - sy) / len) * flip;
        const ny = ((tx - sx) / len) * flip;
        // A quadratic curve only reaches half way to its control point, hence the 2x.
        const cx = (sx + tx) / 2 + nx * lane * PARALLEL_SPACING * 2;
        const cy = (sy + ty) / 2 + ny * lane * PARALLEL_SPACING * 2;
        makeRoomForArrow({ x: cx, y: cy });
        path = `M ${sx},${sy} Q ${cx},${cy} ${tx},${ty}`;
        // Stagger the labels along the curves too: side by side they'd still overlap where the
        // link runs steeply and the labels are wider than the gap between lanes.
        // Measured along the pair's canonical direction, like the bow, so opposite-way links agree.
        const along = Math.min(0.8, Math.max(0.2, 0.5 + lane * 0.18));
        const t = flip === 1 ? along : 1 - along;
        labelX = (1 - t) ** 2 * sx + 2 * (1 - t) * t * cx + t ** 2 * tx;
        labelY = (1 - t) ** 2 * sy + 2 * (1 - t) * t * cy + t ** 2 * ty;
    } else {
        makeRoomForArrow(edgeStyle === 'straight' ? (d.parentEnd === 'source' ? { x: tx, y: ty } : { x: sx, y: sy }) : null);
        [path, labelX, labelY] =
            edgeStyle === 'straight'
                ? getStraightPath({ sourceX: sx, sourceY: sy, targetX: tx, targetY: ty })
                : getBezierPath({ sourceX: sx, sourceY: sy, targetX: tx, targetY: ty, sourcePosition: sPos, targetPosition: tPos });
    }

    // High contrast keeps every link at full strength: fading unselected links hides them from low-vision users.
    const dimmed = d.dimmed && !highContrast;
    const color = linkColor(d.util, d.down);
    // On-screen direction of source -> target, for the tx/rx arrows in the label.
    const angle = (Math.atan2(ty - sy, tx - sx) * 180) / Math.PI;
    const width = (d.down ? 3 : linkWidth(d.util)) + (selected || d.emphasized ? 1.5 : 0);
    // Flow speed: the shimmer travels faster as utilisation climbs (idle ~ 1.4s, saturated ~ 0.4s).
    const flowDur = Math.max(0.4, 1.4 - (d.util ?? 0) / 100);
    // Selection focus: a selected device's links come forward, the rest fade back.
    const baseOpacity = d.down ? 0.5 : 0.9;
    const opacity = dimmed ? baseOpacity * 0.22 : baseOpacity;

    return (
        <>
            {/* Also the parent: an outline in the parent colour, so the wire inside keeps its load colour. */}
            {arrow && (
                <g style={{ pointerEvents: 'none', opacity: dimmed ? 0.2 : 0.95, transition: 'opacity 400ms var(--ease-fluid)' }}>
                    <path d={path} fill="none" stroke="var(--map-parent)" strokeWidth={width + 6} />
                    <path d={path} fill="none" stroke="var(--xy-background-color)" strokeWidth={width + 2} />
                    <path d={arrow} fill="var(--map-parent)" />
                </g>
            )}
            {/* The wire: one solid, substantial line coloured by load - this carries the body.
                Down = a dimmer, static dashed line so it never reads as a "busy" link. */}
            <BaseEdge
                id={id}
                path={path}
                style={{
                    stroke: color,
                    strokeWidth: width,
                    strokeLinecap: arrow ? 'butt' : 'round',
                    opacity,
                    cursor: 'pointer', // click an edge to open its utilisation history
                    // Down = dotted; otherwise the medium's dash (wireless dashes) so the type
                    // reads at a glance without losing the load colour.
                    strokeDasharray: d.down ? '2 8' : mediaDash(d.mediaType),
                    // colour glides rather than snaps as utilisation changes
                    transition: 'stroke 600ms var(--ease-fluid), stroke-width 250ms var(--ease-fluid), opacity 400ms var(--ease-fluid)',
                }}
            />
            {/* Flow accent (up only): a slim white shimmer gliding over the solid wire - shows
                the link is live + the throughput direction, without the chunky-dash "motorway".
                Period 12 divides the keyframe\'s -24 offset -> seamless loop. */}
            {!d.down && !dimmed && (
                <path
                    className="mm-edge-flow"
                    d={path}
                    fill="none"
                    stroke="rgba(255,255,255,0.80)"
                    strokeWidth={Math.max(1.5, width * 0.42)}
                    strokeLinecap={arrow ? 'butt' : 'round'}
                    strokeDasharray="4 8"
                    style={{
                        pointerEvents: 'none',
                        animation: `dashflow ${flowDur.toFixed(2)}s linear infinite`,
                        transition: 'stroke-width 250ms var(--ease-fluid)',
                    }}
                />
            )}
            {!d.hideLabel && (
            <EdgeLabelRenderer>
                <div
                    style={{
                        transform: `translate(-50%, -50%) translate(${labelX}px, ${labelY}px)`,
                        borderColor: color,
                        opacity: dimmed ? 0.3 : 1,
                        transition: 'opacity 400ms var(--ease-fluid)',
                    }}
                    onMouseEnter={d.onHover ? (e) => d.onHover?.({ x: e.clientX, y: e.clientY }) : undefined}
                    onMouseMove={d.onHover ? (e) => d.onHover?.({ x: e.clientX, y: e.clientY }) : undefined}
                    onMouseLeave={d.onHover ? () => d.onHover?.(null) : undefined}
                    className="mm-edge-label group pointer-events-auto absolute flex items-center gap-1 rounded-full border bg-surface/90 px-2 py-0.5 text-[10px] font-medium tabular-nums text-white/85 shadow-[0_4px_14px_-4px_rgba(0,0,0,0.85)] ring-1 ring-white/10"
                >
                    {d.down ? (
                        <span>down</span>
                    ) : d.abMbps != null || d.baMbps != null ? (
                        <>
                            <DirRate mbps={d.abMbps} angle={angle} />
                            <DirRate mbps={d.baMbps} angle={angle + 180} />
                            {capLabel(d, false) ? <span className="text-white/55">{capLabel(d, false)}</span> : null}
                        </>
                    ) : (
                        <span>{capLabel(d, true)}</span>
                    )}
                    {/* Hover the label -> a ✕ to remove the link (confirm dialog in MapCanvas). */}
                    {d.onRemove && (
                        <button
                            type="button"
                            title="Remove this link"
                            onClick={(e) => {
                                e.stopPropagation();
                                d.onRemove?.();
                            }}
                            className="-mr-1 grid h-3.5 w-3.5 shrink-0 place-items-center rounded-full text-white/0 transition-colors duration-200 ease-fluid group-hover:text-white/45 hover:!bg-rose-500/20 hover:!text-rose-300"
                        >
                            <X weight="bold" className="h-2.5 w-2.5" />
                        </button>
                    )}
                </div>
            </EdgeLabelRenderer>
            )}
            {/* OSPF cost per end (directional). Lifted off the wire (perpendicular to the link)
                so it doesn't sit on the line or collide with the centred load label - the readability
                gripe in GitHub #22. Size + colour are operator prefs. */}
            {!dimmed && (d.aCost != null || d.bCost != null) && (() => {
                // Unit perpendicular to the link, pointing "up" for a left-to-right link (screen
                // y is down), so the badge floats above the wire rather than on it.
                const dx = tx - sx, dy = ty - sy;
                const len = Math.hypot(dx, dy) || 1;
                const px = (dy / len) * OSPF_OFFSET;
                const py = (-dx / len) * OSPF_OFFSET;
                return (
                    <EdgeLabelRenderer>
                        {d.aCost != null && (
                            <CostBadge x={sx + dx * 0.22 + px} y={sy + dy * 0.22 + py} cost={d.aCost} size={ospfSize} color={ospfColor} />
                        )}
                        {d.bCost != null && (
                            <CostBadge x={sx + dx * 0.78 + px} y={sy + dy * 0.78 + py} cost={d.bCost} size={ospfSize} color={ospfColor} />
                        )}
                    </EdgeLabelRenderer>
                );
            })()}
        </>
    );
}

// How far (px) the OSPF cost badge floats off the link line.
const OSPF_OFFSET = 16;

const OSPF_SIZE_CLASS: Record<OspfCostSize, string> = {
    sm: 'text-[9px] px-1',
    md: 'text-[11px] px-1.5 py-px',
    lg: 'text-[13px] px-2 py-0.5',
};

/** An OSPF-cost chip near one end of a link: dark pill, operator-coloured text + border. */
function CostBadge({ x, y, cost, size, color }: { x: number; y: number; cost: number; size: OspfCostSize; color: string }) {
    return (
        <div
            style={{ transform: `translate(-50%, -50%) translate(${x}px, ${y}px)`, color, borderColor: color }}
            className={`pointer-events-none absolute rounded-full border bg-surface/85 font-semibold tabular-nums shadow-[0_2px_8px_-2px_rgba(0,0,0,0.85)] ${OSPF_SIZE_CLASS[size]}`}
            title={`OSPF cost ${cost}`}
        >
            {cost}
        </div>
    );
}
