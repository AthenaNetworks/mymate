import { useEffect, useRef, useState } from 'react';
import { CaretLeft, CaretRight, Pause, Play, SlidersHorizontal, SquaresFour } from '@phosphor-icons/react';
import { useDeviceList } from '../../devices/api/getDevices';
import { useMapChannel } from '../../topology/hooks/useMapChannel';
import { useDashboardCycleS, useDashboardScope } from '../../../lib/shellStore';
import { describeScope } from '../../../lib/scope';
import { useMaps } from '../../maps/api/maps';
import { DeviceCard } from './DeviceCard';
import { DashboardSelectionDialog } from './DashboardSelectionDialog';

// Card footprint (px) used to compute how many fit per page. Keep in step with DeviceCard.
const CARD_W = 248;
const CARD_H = 132;
const GAP = 16;

// The list endpoint's cap on cards per page.
const MAX_PAGE = 200;

export function DashboardView() {
    // Live status: the handler folds DeviceStatusChanged into every cached device query, so
    // cards re-render the moment a device flips up/down (resyncs on reconnect).
    useMapChannel();

    // Which devices: an include / exclude scope (null = every device), kept in this browser.
    const scope = useDashboardScope();
    const cycleS = useDashboardCycleS();
    const { data: maps } = useMaps();

    const [editing, setEditing] = useState(false);
    const [page, setPage] = useState(0);
    const [paused, setPaused] = useState(false);
    const [dims, setDims] = useState({ cols: 1, rows: 1 });
    const gridRef = useRef<HTMLDivElement>(null);

    // Measure the grid to learn how many cards fit -> page size.
    useEffect(() => {
        const el = gridRef.current;
        if (!el) return;
        const measure = () => {
            const cols = Math.max(1, Math.floor((el.clientWidth + GAP) / (CARD_W + GAP)));
            const rows = Math.max(1, Math.floor((el.clientHeight + GAP) / (CARD_H + GAP)));
            setDims((d) => (d.cols === cols && d.rows === rows ? d : { cols, rows }));
        };
        measure();
        const ro = new ResizeObserver(measure);
        ro.observe(el);
        return () => ro.disconnect();
    }, []);

    // The grid pages on the server (GitHub #22): one request per screenful, sorted down-first
    // (then unknown, then up, by name) so outages are never hidden behind the rotation.
    // The selection is resolved on the server (GET /devices?scope=), so it can name any number of
    // devices, and a restricted operator still only gets what they can see.
    const pageSize = Math.min(MAX_PAGE, Math.max(1, dims.cols * dims.rows));
    const filter = scope ? { scope } : {};
    const { data } = useDeviceList({ ...filter, sort: 'status', page: page + 1, per_page: pageSize }, { refetchInterval: 30_000 });
    const { data: downPage } = useDeviceList({ ...filter, status: 'down', per_page: 1, fields: 'summary' }, { refetchInterval: 30_000 });
    const total = data?.meta.total ?? 0;
    const pageCount = data?.meta.last_page ?? 0;
    const current = data?.data ?? [];
    const downCount = downPage?.meta.total ?? 0;

    // Keep the page index in range when the set / fit changes.
    useEffect(() => {
        setPage((p) => (p >= pageCount ? 0 : p));
    }, [pageCount]);

    // Auto-cycle pages (paused on hover/focus or when only one page).
    useEffect(() => {
        if (pageCount <= 1 || paused) return;
        const id = setInterval(() => setPage((p) => (p + 1) % pageCount), cycleS * 1000);
        return () => clearInterval(id);
    }, [pageCount, paused, cycleS]);

    return (
        <div className="flex h-full flex-col gap-3 p-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex items-center gap-3">
                    <span className="grid h-9 w-9 place-items-center rounded-xl bg-emerald-500/15 text-emerald-300 ring-1 ring-emerald-400/20">
                        <SquaresFour weight="light" className="h-5 w-5" />
                    </span>
                    <div>
                        <h1 className="text-base font-bold tracking-tight text-white">Dashboard</h1>
                        <p className="text-xs text-white/40">
                            {total} device{total === 1 ? '' : 's'}
                            {downCount > 0 ? <span className="text-rose-300"> - {downCount} down</span> : null}
                            {/* What the grid is narrowed to, so a wallboard says what it shows. */}
                            {scope && <span className="text-white/35"> - {describeScope(scope, maps)}</span>}
                        </p>
                    </div>
                </div>

                <div className="flex items-center gap-2">
                    {pageCount > 1 && (
                        <div className="flex items-center gap-1 rounded-lg ring-1 ring-white/10">
                            <button
                                onClick={() => setPage((p) => (p - 1 + pageCount) % pageCount)}
                                title="Previous page"
                                className="rounded-l-lg p-2 text-white/55 transition-colors duration-200 hover:bg-white/5 hover:text-white"
                            >
                                <CaretLeft weight="bold" className="h-4 w-4" />
                            </button>
                            <span className="px-0.5 font-mono text-[11px] tabular-nums text-white/40">
                                {page + 1}/{pageCount}
                            </span>
                            <button
                                onClick={() => setPage((p) => (p + 1) % pageCount)}
                                title="Next page"
                                className="rounded-r-lg p-2 text-white/55 transition-colors duration-200 hover:bg-white/5 hover:text-white"
                            >
                                <CaretRight weight="bold" className="h-4 w-4" />
                            </button>
                        </div>
                    )}
                    {pageCount > 1 && (
                        <button
                            onClick={() => setPaused((p) => !p)}
                            title={paused ? 'Resume rotation' : 'Pause rotation'}
                            className="rounded-lg p-2 text-white/55 ring-1 ring-white/10 transition-colors duration-200 hover:bg-white/5 hover:text-white"
                        >
                            {paused ? <Play weight="fill" className="h-4 w-4" /> : <Pause weight="fill" className="h-4 w-4" />}
                        </button>
                    )}
                    <button
                        onClick={() => setEditing(true)}
                        className={`flex items-center gap-2 rounded-full px-3 py-1.5 text-sm font-medium ring-1 transition-colors duration-200 ease-fluid ${
                            scope ? 'bg-emerald-500/10 text-emerald-200 ring-emerald-400/25' : 'text-white/60 ring-white/10 hover:text-white/90'
                        }`}
                    >
                        <SlidersHorizontal weight="bold" className="h-4 w-4" />
                        Edit selection
                    </button>
                </div>
            </div>

            {editing && <DashboardSelectionDialog total={data ? total : null} onClose={() => setEditing(false)} />}

            {/* The card grid - its measured size drives the page size. */}
            <div
                ref={gridRef}
                onMouseEnter={() => setPaused(true)}
                onMouseLeave={() => setPaused(false)}
                className="min-h-0 flex-1"
            >
                {total === 0 ? (
                    <div className="grid h-full place-items-center text-center">
                        <div className="max-w-xs">
                            <p className="text-sm font-medium text-white/70">{data ? 'No devices match this selection' : 'Loading devices...'}</p>
                            {data && <p className="mt-1 text-xs text-white/40">Use "Edit selection" to change it.</p>}
                        </div>
                    </div>
                ) : (
                    <div
                        className="grid gap-4"
                        style={{
                            gridTemplateColumns: `repeat(${dims.cols}, minmax(0, 1fr))`,
                            gridAutoRows: `${CARD_H}px`,
                        }}
                    >
                        {current.map((d) => (
                            <DeviceCard key={d.id} device={d} />
                        ))}
                    </div>
                )}
            </div>

            {/* Page indicator - dots for a few pages, a counter for many. */}
            {pageCount > 1 && (
                <div className="flex shrink-0 items-center justify-center gap-2 text-[11px] text-white/40">
                    {pageCount <= 12 ? (
                        <div className="flex items-center gap-1.5">
                            {Array.from({ length: pageCount }, (_, i) => (
                                <button
                                    key={i}
                                    onClick={() => setPage(i)}
                                    aria-label={`Page ${i + 1}`}
                                    className={`h-1.5 rounded-full transition-all duration-300 ease-fluid ${
                                        i === page ? 'w-5 bg-emerald-400' : 'w-1.5 bg-white/20 hover:bg-white/40'
                                    }`}
                                />
                            ))}
                        </div>
                    ) : (
                        <span className="font-mono tabular-nums">
                            {page + 1} / {pageCount}
                        </span>
                    )}
                    {paused && <span className="uppercase tracking-wide text-white/30">paused</span>}
                </div>
            )}
        </div>
    );
}
