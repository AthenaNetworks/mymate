import type { TreeNode } from './tree';

export const W = 184;
export const H = 86;
export const GAP_Y = 74;
export const INDENT = 22;
const GAP_X = 18;
const STACK_GAP = 24;
/** More childless devices than this under one parent stand in a column instead of a row. */
const ROW_MAX = 3;

export interface Box {
    node: TreeNode;
    x: number;
    y: number;
    up: Box | null;
    /** In a column under its parent, joined to a line down the column's left side. */
    stacked: boolean;
}

/**
 * Each parent centred over its children. A lot of childless ones go in a column, or a switch with
 * fourteen phones would push everything else off the screen.
 */
export function layout(tree: TreeNode[]): Box[] {
    const boxes: Box[] = [];
    let next = 0;
    const put = (node: TreeNode, y: number, up: Box | null): Box => {
        const box: Box = { node, x: 0, y, up, stacked: false };
        boxes.push(box);
        const below = y + H + GAP_Y;
        const leaves = node.children.filter((c) => c.children.length === 0);
        const stack = leaves.length > ROW_MAX ? leaves : [];
        const kids: { x: number }[] = [];
        if (stack.length > 0) {
            const x = next;
            stack.forEach((c, i) => boxes.push({ node: c, x: x + INDENT, y: below + i * (H + STACK_GAP), up: box, stacked: true }));
            next += INDENT + W + GAP_X;
            // The column hangs under the parent's middle like any other child.
            kids.push({ x: x + INDENT - W / 2 - INDENT / 2 });
        }
        for (const c of node.children) if (!stack.includes(c)) kids.push(put(c, below, box));
        if (stack.length > 0 && kids.length === 1) {
            box.x = kids[0].x + W / 2 + INDENT / 2;
        } else if (kids.length === 0) {
            box.x = next;
            next += W + GAP_X;
        } else {
            box.x = (kids[0].x + kids[kids.length - 1].x) / 2;
        }
        return box;
    };
    tree.forEach((n) => put(n, 0, null));
    return boxes;
}
