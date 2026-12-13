/**
 * "Arrange in grid" (Tidy layout menu): lay the selected device cards out in rows and columns.
 * All the maths is in snap points, so every card's top-left corner lands on the map's snap grid:
 *  - each column is as wide as the widest selected card, rounded up to whole snap points, plus the
 *    horizontal gap; each row is as tall as the tallest card, rounded up, plus the vertical gap.
 *    Cards differ in size (face sensors make one taller), so sizing every cell for the biggest
 *    card is what keeps them from overlapping while still lining up;
 *  - the grid's top-left corner is the snap point nearest to where the user clicked.
 */

import { compareIp } from '../../../lib/ipSort';

export { ipKey } from '../../../lib/ipSort';

export type GridOrder = 'name' | 'ip';
/** 'rows' fills across (left to right, then the next row); 'columns' fills down. */
export type GridFill = 'rows' | 'columns';

export interface GridCard {
    id: number;
    w: number;
    h: number;
    // The room the card needs, when more than the card itself: an unmoved inter-map portal is
    // drawn beside its device and follows it, so its cell has to leave space for the portal too.
    reachW?: number;
    reachH?: number;
    name: string; // the name the card shows (alias when set)
    ip: string | null;
}

export interface GridOptions {
    cols: number;
    rows: number;
    gapX: number; // snap points between columns
    gapY: number; // snap points between rows
    snap: number; // snap grid size, px
    order: GridOrder;
    fill: GridFill;
}

const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

/** The near-square starting shape for `count` cards: about sqrt(count) columns. */
export function defaultShape(count: number): { cols: number; rows: number } {
    const cols = Math.max(1, Math.ceil(Math.sqrt(count)));
    return { cols, rows: Math.max(1, Math.ceil(count / cols)) };
}

/**
 * The columns x rows the grid actually uses. Filling across, the column count leads and rows
 * follow from it; filling down, the row count leads. (9 cards in "4 columns" filled down 3 rows
 * deep only needs 3 columns, so the dialog shows this rather than the raw inputs.)
 */
export function gridShape(count: number, cols: number, rows: number, fill: GridFill): { cols: number; rows: number } {
    if (count <= 0) return { cols: 0, rows: 0 };
    if (fill === 'rows') {
        const c = Math.min(count, Math.max(1, cols));
        return { cols: c, rows: Math.ceil(count / c) };
    }
    const r = Math.min(count, Math.max(1, rows));
    return { cols: Math.ceil(count / r), rows: r };
}

/** Cell size in snap points: the biggest card (with its portals) rounded up to whole points, plus the gap. */
export function cellSize(cards: GridCard[], o: Pick<GridOptions, 'gapX' | 'gapY' | 'snap'>): { w: number; h: number } {
    const maxW = Math.max(1, ...cards.map((c) => Math.max(c.w, c.reachW ?? 0)));
    const maxH = Math.max(1, ...cards.map((c) => Math.max(c.h, c.reachH ?? 0)));
    return { w: Math.ceil(maxW / o.snap) + o.gapX, h: Math.ceil(maxH / o.snap) + o.gapY };
}

/** The snap point nearest to a flow position. */
export function nearestSnapPoint(p: { x: number; y: number }, snap: number): { x: number; y: number } {
    // `+ 0` turns a -0 (rounding a small negative) into 0.
    return { x: Math.round(p.x / snap) * snap + 0, y: Math.round(p.y / snap) * snap + 0 };
}

/** Cards in placement order. Ties fall back to the name, then the id, so a repeat run is stable. */
export function sortCards(cards: GridCard[], order: GridOrder): GridCard[] {
    const byName = (a: GridCard, b: GridCard) => collator.compare(a.name, b.name) || a.id - b.id;
    return [...cards].sort((a, b) => (order === 'ip' ? compareIp(a.ip, b.ip) || byName(a, b) : byName(a, b)));
}

/**
 * Top-left of every card, starting the grid at `origin` (already on a snap point). The cards are
 * placed in the order given: sort them once with sortCards, not on every pointer move.
 */
export function gridPositions(cards: GridCard[], o: Omit<GridOptions, 'order'>, origin: { x: number; y: number }): Record<number, { x: number; y: number }> {
    const out: Record<number, { x: number; y: number }> = {};
    const { cols, rows } = gridShape(cards.length, o.cols, o.rows, o.fill);
    const cell = cellSize(cards, o);
    cards.forEach((c, i) => {
        const col = o.fill === 'rows' ? i % cols : Math.floor(i / rows);
        const row = o.fill === 'rows' ? Math.floor(i / cols) : i % rows;
        out[c.id] = { x: origin.x + col * cell.w * o.snap, y: origin.y + row * cell.h * o.snap };
    });
    return out;
}
