import { MagnifyingGlass } from '@phosphor-icons/react';
import { useEffect, useMemo, useRef, useState, type KeyboardEvent } from 'react';
import { StatusDot } from '../../../components/StatusDot';
import type { CheckedDevice } from '../api/topologies';

/** The most it lists; typing more narrows it down. */
const MAX = 50;

/**
 * Finds a device on the diagram by name or address. A button with a panel above it, like the geo
 * map's search (GoToLocation). `/` opens it; Esc clears the box, then closes it.
 */
export function FindDevice({ devices, onFind }: { devices: CheckedDevice[]; onFind: (id: number) => void }) {
    const wrap = useRef<HTMLDivElement>(null);
    const input = useRef<HTMLInputElement>(null);
    const list = useRef<HTMLDivElement>(null);
    const [open, setOpen] = useState(false);
    const [q, setQ] = useState('');
    const [at, setAt] = useState(0);
    const query = q.trim().toLowerCase();
    const matches = useMemo(
        () => (query ? devices.filter((d) => d.name.toLowerCase().includes(query) || (d.mgmt_ip ?? '').includes(query)) : []),
        [devices, query],
    );
    const shown = matches.slice(0, MAX);

    useEffect(() => {
        const onKey = (e: globalThis.KeyboardEvent) => {
            if (e.key !== '/' || e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey) return;
            if ((e.target as HTMLElement).closest?.('input, textarea, select, [contenteditable=true]') || document.querySelector('[role=dialog], [role=menu]')) return;
            e.preventDefault(); // keeps the / out of the box, and Firefox's quick find away
            setOpen(true);
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);
    useEffect(() => {
        if (!open) return;
        input.current?.focus();
        input.current?.select();
        const onDown = (e: PointerEvent) => {
            if (!wrap.current?.contains(e.target as Node)) setOpen(false);
        };
        // Capture: the diagram keeps its own presses to itself.
        document.addEventListener('pointerdown', onDown, true);
        return () => document.removeEventListener('pointerdown', onDown, true);
    }, [open]);
    useEffect(() => {
        list.current?.querySelector(`[data-k="${at}"]`)?.scrollIntoView({ block: 'nearest' });
    }, [at]);

    const pick = (d: CheckedDevice) => {
        setOpen(false);
        onFind(d.id);
    };
    const onKeyDown = (e: KeyboardEvent) => {
        e.stopPropagation(); // the diagram's own keys stay out of it
        const step = { ArrowDown: 1, ArrowUp: -1 }[e.key];
        if (e.key === 'Escape') q ? setQ('') : setOpen(false);
        else if (e.key === 'Enter' && e.target === input.current && shown[at]) pick(shown[at]);
        else if (step && shown.length > 0) setAt((i) => (i + step + shown.length) % shown.length);
        else return;
        e.preventDefault();
    };

    return (
        <div ref={wrap} className="relative" onKeyDown={open ? onKeyDown : undefined}>
            <button
                type="button"
                onClick={() => setOpen((o) => !o)}
                aria-expanded={open}
                aria-label="Find a device"
                title="Find a device (/)"
                className={`grid h-9 w-9 place-items-center rounded-full bg-surface/95 shadow-[0_10px_30px_-10px_rgba(0,0,0,0.9)] ring-1 backdrop-blur-xl transition-colors ${open ? 'text-emerald-300 ring-emerald-400/45' : 'text-white/75 ring-white/15 hover:text-white'}`}
            >
                <MagnifyingGlass weight="bold" className="h-[18px] w-[18px]" />
            </button>
            {open && (
                <div className="nowheel absolute bottom-[calc(100%+0.6rem)] left-0 w-[21rem] max-w-[calc(100vw-5rem)] rounded-2xl bg-surface/95 p-2.5 shadow-[0_30px_80px_-20px_rgba(0,0,0,0.9)] ring-1 ring-white/10 backdrop-blur-xl">
                    <div className="relative">
                        <MagnifyingGlass weight="bold" className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-white/55" />
                        <input
                            ref={input}
                            type="search"
                            value={q}
                            onChange={(e) => { setQ(e.target.value); setAt(0); }}
                            placeholder="Device name or IP"
                            aria-label="Device name or IP"
                            autoComplete="off"
                            spellCheck={false}
                            className="w-full rounded-lg bg-white/[0.04] py-2 pl-8 pr-2 text-base text-white outline-none ring-1 ring-white/10 transition placeholder:text-white/50 focus:ring-emerald-400/45 sm:text-[13px] [&::-webkit-search-cancel-button]:hidden"
                        />
                    </div>
                    {query && (
                        <div ref={list} className="mt-1.5 max-h-60 overflow-y-auto">
                            {matches.length > MAX && <p className="mx-2 mb-1 text-[11.5px] text-amber-300">Showing {MAX} of {matches.length}. Keep typing to narrow it down.</p>}
                            {matches.length === 0 && <p className="mx-2 my-1.5 text-xs text-white/60">No devices match.</p>}
                            {shown.map((d, i) => (
                                <button
                                    key={d.id}
                                    data-k={i}
                                    type="button"
                                    onClick={() => pick(d)}
                                    onMouseEnter={() => setAt(i)}
                                    className={`flex w-full items-center gap-2.5 rounded-lg px-2 py-1.5 text-left ${i === at ? 'bg-white/[0.08]' : ''}`}
                                >
                                    <StatusDot status={d.status} paused={d.paused} pausedAt={d.facts.paused_at} />
                                    <span className="min-w-0 flex-1 truncate text-[13px] text-white/90">{d.name}</span>
                                    <span className="shrink-0 font-mono text-[11px] text-white/60">{d.mgmt_ip ?? 'No IP'}</span>
                                </button>
                            ))}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
