import { LOSS_BANDS, lossBand, type SmokeData, type SmokeStep } from './smoke';

// The shapes of a smoke graph, shared by the full graph and the strip: a handful of combined paths,
// not a shape per step.

export interface PlotBox {
    l: number;
    t: number;
    w: number;
    h: number;
}

/** The outline of a band between two values of each step, split where nothing answered. */
function band(steps: SmokeStep[], x: (t: number) => string, y: (v: number) => string, stepMs: number, lo: keyof SmokeStep, hi: keyof SmokeStep): string {
    let d = '';
    for (let i = 0; i < steps.length; i++) {
        if (steps[i].median === null) continue;
        let j = i;
        while (j + 1 < steps.length && steps[j + 1].median !== null) j++;
        d += `M${x(steps[i].t)} ${y(steps[i][hi] as number)}`;
        for (let k = i; k <= j; k++) d += `V${y(steps[k][hi] as number)}H${x(steps[k].t + stepMs)}`;
        for (let k = j; k >= i; k--) d += `V${y(steps[k][lo] as number)}H${x(steps[k].t)}`;
        d += 'Z';
        i = j;
    }
    return d;
}

/**
 * `marks` is the narrowest a loss column and a loss block are drawn, and the block's height, in px:
 * a step can be a pixel wide, and its dash of line is easy to miss.
 */
export function smokePaths({ steps, stepMs }: SmokeData, from: number, span: number, box: PlotBox, yMax: number, marks: { column: number; block: number; blockH: number }) {
    const x = (t: number) => (box.l + ((t - from) / span) * box.w).toFixed(1);
    const y = (v: number) => (box.t + (1 - Math.min(v, yMax) / yMax) * box.h).toFixed(1);
    const medians = LOSS_BANDS.map(() => '');
    // A step with loss also gets a faint column and a block on the 0 line in its loss colour.
    const columns = LOSS_BANDS.map(() => '');
    const blocks = LOSS_BANDS.map(() => '');
    const stepW = (stepMs / span) * box.w;
    const base = box.t + box.h;
    let down = '';
    for (const s of steps) {
        const loss = lossBand(s.loss ?? 0);
        if (s.median !== null) medians[loss] += `M${x(s.t)} ${y(s.median)}H${x(s.t + stepMs)}`;
        else if (s.loss !== null) down += `M${x(s.t)} ${box.t}H${x(s.t + stepMs)}V${base}H${x(s.t)}Z`;
        if (!s.loss) continue;
        const mid = box.l + ((s.t + stepMs / 2 - from) / span) * box.w;
        const col = Math.max(stepW, marks.column);
        const blk = Math.max(stepW, marks.block);
        if (s.median !== null) columns[loss] += `M${(mid - col / 2).toFixed(1)} ${box.t}h${col.toFixed(1)}V${base}h${(-col).toFixed(1)}Z`;
        blocks[loss] += `M${(mid - blk / 2).toFixed(1)} ${base - marks.blockH}h${blk.toFixed(1)}v${marks.blockH}h${(-blk).toFixed(1)}Z`;
    }
    return {
        outer: band(steps, x, y, stepMs, 'low', 'high'),
        whole: band(steps, x, y, stepMs, 'min', 'max'),
        half: band(steps, x, y, stepMs, 'q1', 'q3'),
        medians,
        columns,
        blocks,
        down,
    };
}
