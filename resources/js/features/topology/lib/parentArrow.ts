import { Position } from '@xyflow/react';

/** How far the arrowhead reaches back from the parent's card; the line stops where it starts. */
export const ARROW_LENGTH = 14;

type Vec = { x: number; y: number };

/** The way out of a card on the side a line attaches to. */
export function outward(side: Position): Vec {
    switch (side) {
        case Position.Left: return { x: -1, y: 0 };
        case Position.Right: return { x: 1, y: 0 };
        case Position.Top: return { x: 0, y: -1 };
        default: return { x: 0, y: 1 };
    }
}

/** Unit vector from one point towards another. */
export function towards(from: Vec, to: Vec): Vec {
    const len = Math.hypot(to.x - from.x, to.y - from.y) || 1;
    return { x: (to.x - from.x) / len, y: (to.y - from.y) / len };
}

/** Path of an arrowhead with its tip at `tip`, opening along `back` (a unit vector). */
export function arrowPath(tip: Vec, back: Vec, halfWidth: number): string {
    const bx = tip.x + back.x * ARROW_LENGTH;
    const by = tip.y + back.y * ARROW_LENGTH;
    return `M ${tip.x},${tip.y} L ${bx - back.y * halfWidth},${by + back.x * halfWidth} L ${bx + back.y * halfWidth},${by - back.x * halfWidth} Z`;
}
