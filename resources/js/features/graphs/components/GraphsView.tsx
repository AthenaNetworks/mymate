import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { CaretDown, CaretLeft, CaretRight, ChartLine, Check, DownloadSimple, MagnifyingGlass, Plus, PencilSimple, Trash } from '@phosphor-icons/react';
import { useGraphs, useDeleteGraph, useGraphData, useGraphStyleDefaults } from '../api/graphs';
import { GraphChart } from './GraphChart';
import { GraphEditor } from './GraphEditor';
import { downloadGraphCsv, downloadGraphPng, downloadGraphSvg, graphFileBase, type PngLegend } from '../lib/exportGraph';
import { useIsAdmin } from '../../auth/api/auth';
import { setQuery, useLocationHref } from '../../device-page/lib/location';
import { pushToast } from '../../../lib/toast';
import { useListKeys } from '../../../lib/useListKeys';
import { ConfirmDialog } from '../../../components/Dialog';
import type { Graph } from '../../../types';

const RANGES: { key: string; label: string; seconds: number }[] = [
    { key: '1h', label: '1h', seconds: 3600 },
    { key: '6h', label: '6h', seconds: 21600 },
    { key: '24h', label: '24h', seconds: 86400 },
    { key: '7d', label: '7d', seconds: 604800 },
    { key: '30d', label: '30d', seconds: 2592000 },
    { key: '90d', label: '90d', seconds: 7776000 },
    { key: '180d', label: '180d', seconds: 15552000 },
    { key: '365d', label: '1y', seconds: 31536000 },
];

const fmtEnd = (unix: number) => new Date(unix * 1000).toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });

const pill = (active: boolean) =>
    `min-w-[2.5rem] shrink-0 rounded-full px-2.5 py-1.5 text-xs font-medium transition-colors md:min-w-0 md:py-1 ${active ? 'bg-white/10 text-white/90 ring-1 ring-white/15' : 'text-white/45 hover:text-white/75'}`;

// Toolbar icon buttons: 44px tall on a phone, compact from tablet width up.
const iconBtn = 'grid h-11 w-10 place-items-center rounded-lg text-white/45 md:h-auto md:w-auto md:p-1.5';

const DEFAULT_RANGE = '24h';

/**
 * The view's state from the URL, so a link (or a reload) reproduces it: `?graph=` the graph,
 * `?range=` the range preset and `?end=` where a stepped-back window ends (unix seconds). Bad or
 * default values read as the default (24h, ending now); `stale` lists the params to drop.
 */
function graphsQuery(href: string): { graph: number | null; range: string; end: number | null; stale: string[] } {
    const params = new URL(href, window.location.origin).searchParams;
    const stale: string[] = [];
    const posInt = (key: string) => {
        const raw = params.get(key);
        if (raw === null) return null;
        const n = Number(raw);
        if (Number.isInteger(n) && n > 0) return n;
        stale.push(key);
        return null;
    };
    const graph = posInt('graph');
    const rawRange = params.get('range');
    const range = rawRange !== null && RANGES.some((r) => r.key === rawRange) ? rawRange : DEFAULT_RANGE;
    if (rawRange !== null && (range !== rawRange || range === DEFAULT_RANGE)) stale.push('range');
    let end = posInt('end');
    if (end !== null && end >= Date.now() / 1000) {
        end = null; // a window ending in the future is just "now"
        stale.push('end');
    }
    return { graph, range, end, stale };
}

/**
 * The graph list on a phone: a full-width button naming the current graph that opens a
 * searchable menu, standing in for the side list (which leaves the chart no room there).
 * The keys work as in the map switcher: arrows move, Enter picks, Esc clears then closes.
 */
function GraphPicker({ graphs, selected, onSelect }: { graphs: Graph[]; selected: Graph | null; onSelect: (id: number) => void }) {
    const [open, setOpen] = useState(false);
    const [q, setQ] = useState('');
    const trigger = useRef<HTMLButtonElement>(null);
    const listId = useId();
    const shown = useMemo(() => {
        const needle = q.trim().toLowerCase();
        return needle === '' ? graphs : graphs.filter((g) => g.name.toLowerCase().includes(needle));
    }, [graphs, q]);
    const index = selected ? graphs.findIndex((g) => g.id === selected.id) : -1;

    function close() {
        setOpen(false);
        setQ('');
        trigger.current?.focus();
    }
    function pick(id: number) {
        onSelect(id);
        close();
    }
    const { hi, showHi, setHighlight, rowRefs, onKeyDown } = useListKeys(shown, {
        open,
        query: q,
        clearQuery: () => setQ(''),
        onPick: (g) => pick(g.id),
        onClose: close,
    });
    const optionId = (i: number) => `${listId}-${i}`;

    return (
        <div className="relative min-w-0 flex-1">
            <button
                ref={trigger}
                type="button"
                onClick={() => (open ? close() : setOpen(true))}
                aria-haspopup="listbox"
                aria-expanded={open}
                className={`flex h-11 w-full items-center gap-2 rounded-xl bg-white/5 px-3 text-left ring-1 transition-colors ${open ? 'ring-emerald-400/50' : 'ring-white/10'}`}
            >
                <ChartLine weight="bold" className="h-4 w-4 shrink-0 text-emerald-300/80" />
                <span className="min-w-0 flex-1 truncate text-[15px] font-semibold text-white">{selected?.name ?? 'Choose a graph'}</span>
                {index >= 0 && <span className="font-mono text-[11px] text-white/45">{index + 1}/{graphs.length}</span>}
                <CaretDown weight="bold" className="h-3.5 w-3.5 shrink-0 text-white/60" />
            </button>
            {open && (
                <>
                    <button aria-hidden tabIndex={-1} className="fixed inset-0 z-30 cursor-default bg-black/50" onClick={close} />
                    <div className="absolute inset-x-0 z-40 mt-1.5 rounded-2xl bg-surface/95 p-2 shadow-[0_24px_60px_-16px_rgba(0,0,0,0.95)] ring-1 ring-white/10">
                        <label className="flex h-10 items-center gap-2 rounded-lg bg-white/5 px-2.5 ring-1 ring-white/10 focus-within:ring-emerald-400/40">
                            <MagnifyingGlass weight="bold" className="h-3.5 w-3.5 shrink-0 text-white/45" />
                            <input
                                autoFocus
                                value={q}
                                onChange={(e) => {
                                    setQ(e.target.value);
                                    setHighlight(0);
                                }}
                                onKeyDown={onKeyDown}
                                role="combobox"
                                aria-expanded
                                aria-controls={listId}
                                aria-autocomplete="list"
                                aria-activedescendant={showHi && shown[hi] ? optionId(hi) : undefined}
                                placeholder="Search graphs"
                                aria-label="Search graphs"
                                className="w-full border-0 bg-transparent text-[15px] text-white/90 outline-none placeholder:text-white/35"
                            />
                        </label>
                        <ul id={listId} role="listbox" aria-label="Graphs" className="mt-1.5 max-h-[60vh] space-y-0.5 overflow-y-auto">
                            {shown.map((g, i) => {
                                const on = g.id === selected?.id;
                                const lit = showHi && i === hi;
                                return (
                                    <li key={g.id} role="presentation">
                                        <button
                                            ref={(el) => {
                                                rowRefs.current[i] = el;
                                            }}
                                            id={optionId(i)}
                                            type="button"
                                            role="option"
                                            tabIndex={-1}
                                            aria-selected={on}
                                            onClick={() => pick(g.id)}
                                            className={`flex min-h-11 w-full items-center gap-2.5 rounded-lg px-2.5 text-left text-[15px] transition-colors ${on ? 'bg-white/[0.07] text-white' : lit ? 'bg-white/5 text-white/90' : 'text-white/75 hover:bg-white/[0.04]'} ${lit ? 'ring-1 ring-white/15' : ''}`}
                                        >
                                            <ChartLine weight="light" className="h-4 w-4 shrink-0 text-emerald-300/70" />
                                            <span className="min-w-0 flex-1 truncate">{g.name}</span>
                                            {on && <Check weight="bold" className="h-4 w-4 shrink-0 text-emerald-300" />}
                                        </button>
                                    </li>
                                );
                            })}
                        </ul>
                        {shown.length === 0 && <p className="px-2.5 py-3 text-sm text-white/45">No graphs match.</p>}
                    </div>
                </>
            )}
        </div>
    );
}

export function GraphsView() {
    const isAdmin = useIsAdmin();
    const { data: graphs } = useGraphs();
    const del = useDeleteGraph();
    // The selected graph, range and window end live in the URL so a link or a reload shows the
    // same view; with no graph, or one that no longer exists, the first graph shows. `end` is
    // where the window ends, unix seconds; null follows now. The arrows step it a whole window (GH #59).
    const href = useLocationHref();
    const { graph: wanted, range, end, stale } = useMemo(() => graphsQuery(href), [href]);
    const setRange = (key: string) => setQuery({ range: key === DEFAULT_RANGE ? null : key, end: null });
    const setEnd = (unix: number | null) => setQuery({ end: unix === null ? null : String(unix) });
    const [editing, setEditing] = useState<Graph | 'new' | null>(null);
    const [exportOpen, setExportOpen] = useState(false);
    const [confirmDelete, setConfirmDelete] = useState(false);
    const svgRef = useRef<SVGSVGElement>(null);
    const legendRef = useRef<PngLegend | null>(null);

    const selected = graphs?.find((g) => g.id === wanted) ?? graphs?.[0] ?? null;
    const selectedId = selected?.id ?? null;
    const select = (id: number) => setQuery({ graph: String(id) });
    // Tidy the URL once graphs load: a graph id that's gone (deleted, or a stale link) becomes the
    // one shown, and bad or default range/end values are dropped. Replaces, so Back is unchanged.
    const staleGraph = graphs !== undefined && wanted !== null && wanted !== selectedId;
    useEffect(() => {
        if (!staleGraph && stale.length === 0) return;
        const patch: Record<string, string | null> = Object.fromEntries(stale.map((k) => [k, null]));
        if (staleGraph) patch.graph = selectedId === null ? null : String(selectedId);
        setQuery(patch);
    }, [staleGraph, stale, selectedId]);
    const { data: graphData, isLoading } = useGraphData(editing ? null : selectedId, range, end);
    const rangeSeconds = RANGES.find((r) => r.key === range)?.seconds ?? 86400;
    // Step from the window the server actually served (it clamps to what's kept).
    const servedEnd = end ?? graphData?.to ?? Math.floor(Date.now() / 1000);
    const atOldest = graphData?.to !== undefined && end !== null && graphData.to > end;
    function step(dir: -1 | 1) {
        const next = servedEnd + dir * rangeSeconds;
        setEnd(next >= Date.now() / 1000 ? null : next);
    }
    const { data: styleDefaults } = useGraphStyleDefaults();
    // A graph draws with its own fill/stacking if it has any, otherwise the house default. The
    // palette is always the house default (a series pins its own colour in the editor instead).
    const base = selected?.config.style ?? styleDefaults ?? null;
    const style = base
        ? { fill: base.fill, stacked: base.stacked, color_mode: base.color_mode ?? styleDefaults?.color_mode, palette: styleDefaults?.palette }
        : null;

    function exportGraph(kind: 'png' | 'svg' | 'csv') {
        setExportOpen(false);
        const name = graphFileBase(selected?.name ?? 'graph', range);
        try {
            if (kind === 'csv') {
                if (graphData) downloadGraphCsv(graphData, name);
            } else if (svgRef.current) {
                if (kind === 'svg') downloadGraphSvg(svgRef.current, name);
                else {
                    // the title and key from the page, so the image stands on its own (GitHub #59)
                    const span = graphData?.from !== undefined && graphData.to !== undefined ? `${fmtEnd(graphData.from)} to ${fmtEnd(graphData.to)}` : null;
                    downloadGraphPng(svgRef.current, name, 2, {
                        title: selected?.name,
                        subtitle: [RANGES.find((r) => r.key === range)?.label, span].filter(Boolean).join(', ') || undefined,
                        legend: legendRef.current,
                    }).catch(() => pushToast({ title: "Couldn't export the image", tone: 'down' }));
                }
            }
        } catch {
            pushToast({ title: "Couldn't export the graph", tone: 'down' });
        }
    }

    // Export / edit / delete for the selected graph: beside the picker on a phone, in the chart's
    // header from tablet width up.
    const actions = selected ? (
        <>
            {graphData && (
                <div className="relative">
                    <button onClick={() => setExportOpen((o) => !o)} title="Export" aria-label="Export" className={`${iconBtn} hover:bg-white/5 hover:text-white/85`}><DownloadSimple weight="bold" className="h-4 w-4" /></button>
                    {exportOpen && (
                        <>
                            <button aria-hidden tabIndex={-1} className="fixed inset-0 z-10 cursor-default" onClick={() => setExportOpen(false)} />
                            <div className="absolute right-0 z-20 mt-1 w-32 overflow-hidden rounded-lg bg-surface/95 py-1 text-sm shadow-[0_8px_24px_-8px_rgba(0,0,0,0.8)] ring-1 ring-white/10">
                                <button onClick={() => exportGraph('png')} className="block w-full px-3 py-1.5 text-left text-white/75 hover:bg-white/5 hover:text-white">PNG image</button>
                                <button onClick={() => exportGraph('svg')} className="block w-full px-3 py-1.5 text-left text-white/75 hover:bg-white/5 hover:text-white">SVG vector</button>
                                <button onClick={() => exportGraph('csv')} className="block w-full px-3 py-1.5 text-left text-white/75 hover:bg-white/5 hover:text-white">CSV data</button>
                            </div>
                        </>
                    )}
                </div>
            )}
            {isAdmin && (
                <>
                    <button onClick={() => setEditing(selected)} title="Edit" aria-label="Edit graph" className={`${iconBtn} hover:bg-white/5 hover:text-white/85`}><PencilSimple weight="bold" className="h-4 w-4" /></button>
                    <button onClick={() => setConfirmDelete(true)} title="Delete" aria-label="Delete graph" className={`${iconBtn} hover:bg-rose-500/10 hover:text-rose-300`}><Trash weight="bold" className="h-4 w-4" /></button>
                </>
            )}
        </>
    ) : null;

    function doDelete(id: number) {
        del.mutate(id, {
            onSuccess: () => {
                setConfirmDelete(false);
                setQuery({ graph: null });
                pushToast({ title: 'Graph deleted', tone: 'info' });
            },
            onError: () => pushToast({ title: "Couldn't delete the graph", tone: 'down' }),
        });
    }

    if (editing) {
        return (
            <div className="h-full overflow-y-auto p-6 lg:p-8">
                <div className="animate-rise">
                    <h1 className="mb-4 px-1 text-lg font-bold tracking-tight text-white">{editing === 'new' ? 'New graph' : 'Edit graph'}</h1>
                    <GraphEditor
                        initial={editing === 'new' ? undefined : editing}
                        onDone={() => setEditing(null)}
                        onCancel={() => setEditing(null)}
                    />
                </div>
            </div>
        );
    }

    return (
        <div className="flex h-full flex-col overflow-hidden p-4 sm:p-6 lg:p-8">
            <header className="mb-4 flex items-center justify-between gap-3 sm:mb-6">
                <div className="flex min-w-0 items-center gap-3">
                    <span className="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-emerald-500/15 text-emerald-300 ring-1 ring-emerald-400/20">
                        <ChartLine weight="light" className="h-5 w-5" />
                    </span>
                    <div className="min-w-0">
                        <h1 className="text-lg font-bold tracking-tight text-white">Graphs</h1>
                        <p className="truncate text-xs text-white/40">Custom charts of any number of interfaces</p>
                    </div>
                </div>
                {isAdmin && (
                    <button onClick={() => setEditing('new')} aria-label="New graph" title="New graph" className="flex h-11 w-11 shrink-0 items-center justify-center gap-1.5 rounded-full bg-emerald-500 text-sm font-semibold text-emerald-950 hover:bg-emerald-400 sm:h-auto sm:w-auto sm:px-3.5 sm:py-1.5">
                        <Plus weight="bold" className="h-4 w-4" /> <span className="hidden sm:inline">New graph</span>
                    </button>
                )}
            </header>

            {/* Phone: the graph list folds into a picker, with the graph's actions beside it */}
            {graphs && graphs.length > 0 && (
                <div className="mb-3 flex items-center gap-1 md:hidden">
                    <GraphPicker graphs={graphs} selected={selected} onSelect={select} />
                    {actions}
                </div>
            )}

            <div className="flex min-h-0 flex-1 gap-6">
                {/* Saved graphs list (tablet width and up) */}
                <aside className="hidden w-56 shrink-0 space-y-1 overflow-y-auto md:block">
                    {(graphs ?? []).length === 0 && <p className="px-2 text-xs text-white/35">No graphs yet.</p>}
                    {(graphs ?? []).map((g) => (
                        <button
                            key={g.id}
                            onClick={() => select(g.id)}
                            className={`flex w-full items-center gap-2 rounded-lg px-3 py-2 text-left text-sm transition-colors ${g.id === selectedId ? 'bg-white/[0.06] text-white ring-1 ring-white/10' : 'text-white/60 hover:bg-white/[0.03] hover:text-white/85'}`}
                        >
                            <ChartLine weight="light" className="h-4 w-4 shrink-0 text-emerald-300/70" />
                            <span className="min-w-0 flex-1 truncate">{g.name}</span>
                        </button>
                    ))}
                </aside>

                {/* Selected graph */}
                <main className="min-w-0 flex-1 overflow-y-auto">
                    {selected ? (
                        <div className="animate-rise rounded-2xl bg-white/[0.02] p-3 ring-1 ring-white/[0.06] sm:p-4">
                            {/* One row from tablet width up; on a phone the name is in the picker, the
                                ranges become a strip that scrolls sideways and the arrows sit below. */}
                            <div className="mb-3 flex flex-col gap-2 md:flex-row md:items-center md:justify-between md:gap-3">
                                <h2 className="hidden truncate text-base font-semibold text-white/90 md:block">{selected.name}</h2>
                                <div className="flex min-w-0 flex-col gap-2 md:flex-row md:items-center">
                                    <div className="flex items-center gap-0.5 overflow-x-auto rounded-full bg-white/5 p-0.5 ring-1 ring-white/10 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                                        {RANGES.map((r) => (
                                            <button key={r.key} onClick={() => setRange(r.key)} className={pill(range === r.key)}>{r.label}</button>
                                        ))}
                                    </div>
                                    <div className="flex items-center justify-between gap-2">
                                        <div className="flex items-center gap-0.5 rounded-full bg-white/5 p-0.5 ring-1 ring-white/10">
                                            <button onClick={() => step(-1)} disabled={atOldest} title={`Back ${RANGES.find((r) => r.key === range)?.label ?? ''}`} aria-label="Back" className="rounded-full p-2 text-white/55 hover:bg-white/5 hover:text-white/85 disabled:opacity-30 md:p-1"><CaretLeft weight="bold" className="h-3.5 w-3.5" /></button>
                                            {end !== null && (
                                                <button onClick={() => setEnd(null)} title="Back to now" className="px-1.5 font-mono text-[11px] text-white/60 hover:text-white/85">to {fmtEnd(graphData?.to ?? end)}</button>
                                            )}
                                            <button onClick={() => step(1)} disabled={end === null} title="Forward" aria-label="Forward" className="rounded-full p-2 text-white/55 hover:bg-white/5 hover:text-white/85 disabled:opacity-30 md:p-1"><CaretRight weight="bold" className="h-3.5 w-3.5" /></button>
                                        </div>
                                        <div className="hidden items-center gap-2 md:flex">{actions}</div>
                                    </div>
                                </div>
                            </div>
                            {isLoading ? (
                                <div className="grid h-[260px] place-items-center text-sm text-white/40">Loading...</div>
                            ) : graphData ? (
                                <GraphChart data={graphData} style={style} svgRef={svgRef} legendRef={legendRef} />
                            ) : null}
                        </div>
                    ) : (
                        <div className="grid h-full place-items-center text-center">
                            <div className="max-w-xs">
                                <p className="text-sm font-medium text-white/70">No graph selected</p>
                                <p className="mt-1 text-xs text-white/40">{isAdmin ? 'Create a graph to plot any interfaces together, with an optional combined total.' : 'No graphs have been created yet.'}</p>
                            </div>
                        </div>
                    )}
                </main>
            </div>

            {confirmDelete && selected && (
                <ConfirmDialog
                    title="Delete graph"
                    icon={<Trash weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Delete graph <span className="font-semibold text-white/85">"{selected.name}"</span>? The interfaces and their history stay - only this graph is removed.
                        </>
                    }
                    confirmLabel="Delete graph"
                    tone="danger"
                    busy={del.isPending}
                    onConfirm={() => doDelete(selected.id)}
                    onClose={() => setConfirmDelete(false)}
                />
            )}
        </div>
    );
}
