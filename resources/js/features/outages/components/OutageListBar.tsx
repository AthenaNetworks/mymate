import { useEffect, useState, type ReactNode } from 'react';
import { CaretDown, CaretUp, DownloadSimple, MagnifyingGlass, X } from '@phosphor-icons/react';
import { Segments } from '../../availability/components/AvailabilityControls';
import { LIST_VIEWS, type OutageListView } from '../lib/outagePrefs';
import type { SortDir } from '../api/outageInsights';

/**
 * Above the list: how it reads (Outages / By device / Incidents), a search box (the device's name,
 * alias or address, or the cause: sent once typing pauses), what's showing, and a CSV of the
 * outages behind it.
 */
export function OutageListBar({
    view,
    onView,
    search,
    onSearch,
    count,
    onCsv,
    csvBusy,
}: {
    view: OutageListView;
    onView: (v: OutageListView) => void;
    search: string;
    onSearch: (q: string) => void;
    count: ReactNode;
    onCsv: () => void;
    csvBusy: boolean;
}) {
    const [text, setText] = useState(search);
    useEffect(() => setText(search), [search]);
    useEffect(() => {
        if (text === search) return;
        const t = window.setTimeout(() => onSearch(text), 300);
        return () => window.clearTimeout(t);
    }, [text, search, onSearch]);

    return (
        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2.5">
            <div className="flex min-w-0 flex-wrap items-center gap-2.5">
                <span className="flex items-center gap-2 text-xs text-white/50">
                    List <Segments label="List" options={LIST_VIEWS} value={view} onChange={onView} />
                </span>
                <label className="flex w-full items-center gap-1.5 rounded-full bg-white/[0.04] px-3 py-1.5 text-xs text-white/80 ring-1 ring-white/10 focus-within:ring-emerald-400/40 sm:w-64">
                    <MagnifyingGlass className="h-3.5 w-3.5 shrink-0 text-white/45" aria-hidden />
                    <input
                        type="search"
                        value={text}
                        onChange={(e) => setText(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') onSearch(text);
                        }}
                        placeholder="Search device, IP or cause"
                        aria-label="Search the outages: device name, IP address or cause"
                        className="min-w-0 flex-1 bg-transparent outline-none placeholder:text-white/35 [&::-webkit-search-cancel-button]:hidden"
                    />
                    {text !== '' && (
                        <button type="button" onClick={() => onSearch('')} aria-label="Clear the search" className="text-white/45 hover:text-white/85">
                            <X className="h-3.5 w-3.5" />
                        </button>
                    )}
                </label>
            </div>
            <div className="flex items-center gap-3 text-[11px] text-white/45">
                <span>{count}</span>
                <button
                    type="button"
                    onClick={onCsv}
                    disabled={csvBusy}
                    title="Download every outage the list matches as a spreadsheet (CSV), times on your clock"
                    className="flex items-center gap-1.5 rounded-full px-3 py-1 text-xs text-white/70 ring-1 ring-white/10 hover:text-white/90 disabled:opacity-50"
                >
                    <DownloadSimple className="h-3.5 w-3.5" aria-hidden />
                    {csvBusy ? 'Preparing...' : 'CSV'}
                </button>
            </div>
        </div>
    );
}

/** A column header that sorts: click for this column (its usual direction first), again to flip it. */
export function SortButton<S extends string>({ id, label, sort, dir, firstDir, onSort, align = 'left' }: { id: S; label: ReactNode; sort: S; dir: SortDir; firstDir: SortDir; onSort: (s: S, d: SortDir) => void; align?: 'left' | 'right' }) {
    const on = sort === id;
    return (
        <button
            type="button"
            onClick={() => onSort(id, on ? (dir === 'asc' ? 'desc' : 'asc') : firstDir)}
            aria-label={typeof label === 'string' ? `Sort by ${label.toLowerCase()}` : undefined}
            className={`inline-flex items-center gap-1 uppercase tracking-wide hover:text-white/80 ${on ? 'text-white/80' : ''} ${align === 'right' ? 'flex-row-reverse' : ''}`}
        >
            {label}
            {on ? dir === 'asc' ? <CaretUp className="h-3 w-3" weight="bold" /> : <CaretDown className="h-3 w-3" weight="bold" /> : <span className="w-3" />}
        </button>
    );
}

/** "Load 100 more" under a paged list, or nothing when it's all here. */
export function LoadMore({ shown, total, hasMore, loading, onMore, noun }: { shown: number; total: number; hasMore: boolean; loading: boolean; onMore: () => void; noun: string }) {
    if (!hasMore) return null;
    return (
        <div className="py-3 text-center text-xs text-white/45">
            Showing {shown.toLocaleString()} of {total.toLocaleString()} {noun} ·{' '}
            <button type="button" onClick={onMore} disabled={loading} className="text-emerald-300/90 hover:text-emerald-200 hover:underline disabled:opacity-50">
                {loading ? 'Loading...' : 'Load more'}
            </button>
        </div>
    );
}
