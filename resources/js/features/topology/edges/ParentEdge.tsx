import { BaseEdge, getBezierPath, getStraightPath, useInternalNode, type EdgeProps } from '@xyflow/react';
import { getFloatingParams } from '../lib/floatingEdge';
import { ARROW_LENGTH, arrowPath, outward, towards } from '../lib/parentArrow';
import { useEdgeStyle } from '../../../lib/shellStore';
import { useContrast } from '../../../lib/theme';

export type ParentEdgeData = {
    dimmed?: boolean; // a device is selected but this line isn't its - push it back
};

/**
 * A device's recorded parent (`parent_device_id`), drawn from the device (source) to its parent
 * (target) as a thin dashed line with an arrow at the parent. Only where no link joins the two:
 * a link that does is outlined instead (UtilEdge's `parentEnd`).
 */
export function ParentEdge({ id, source, target, sourceX, sourceY, targetX, targetY, sourcePosition, targetPosition, data }: EdgeProps) {
    const d = (data ?? {}) as ParentEdgeData;
    const straight = useEdgeStyle() === 'straight';
    const highContrast = useContrast() === 'high';

    const sourceNode = useInternalNode(source);
    const targetNode = useInternalNode(target);
    let sx = sourceX, sy = sourceY, tx = targetX, ty = targetY, sPos = sourcePosition, tPos = targetPosition;
    if (sourceNode?.measured?.width && targetNode?.measured?.width) {
        const p = getFloatingParams(sourceNode, targetNode);
        sx = p.sx; sy = p.sy; tx = p.tx; ty = p.ty; sPos = p.sourcePos; tPos = p.targetPos;
    }

    const tip = { x: tx, y: ty };
    const back = straight ? towards(tip, { x: sx, y: sy }) : outward(tPos);
    const ends = { sourceX: sx, sourceY: sy, targetX: tx + back.x * ARROW_LENGTH, targetY: ty + back.y * ARROW_LENGTH };
    const [path] = straight ? getStraightPath(ends) : getBezierPath({ ...ends, sourcePosition: sPos, targetPosition: tPos });
    const opacity = d.dimmed && !highContrast ? 0.2 : 0.95;

    return (
        <g style={{ opacity, transition: 'opacity 400ms var(--ease-fluid)' }}>
            <BaseEdge id={id} path={path} style={{ stroke: 'var(--map-parent)', strokeWidth: 2, strokeDasharray: '6 6', strokeLinecap: 'round' }} />
            <path d={arrowPath(tip, back, 7)} fill="var(--map-parent)" />
        </g>
    );
}
