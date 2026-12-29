import { useEffect, useRef, useState } from 'react';
import { CaretDown } from '@phosphor-icons/react';
import { quietBtn } from '../../sites/lib/ui';
import type { CheckedDevice, Strength } from '../api/topologies';
import { KINDS } from '../lib/problems';

/** Limits the list to some kinds of evidence. None ticked means every kind. */
export function EvidenceFilter({ devices, value, onChange }: { devices: CheckedDevice[]; value: ReadonlySet<Strength>; onChange: (v: ReadonlySet<Strength>) => void }) {
    const [open, setOpen] = useState(false);
    const ref = useRef<HTMLDivElement>(null);
    const button = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        if (!open) return;
        const onDown = (e: PointerEvent) => {
            if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false);
        };
        const onKey = (e: KeyboardEvent) => {
            if (e.key !== 'Escape') return;
            setOpen(false);
            button.current?.focus();
        };
        document.addEventListener('pointerdown', onDown);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('pointerdown', onDown);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    const count = (k: Strength) => devices.filter((d) => d.found?.by === k).length;
    // One that's ticked stays listed when its last device is gone, so it can be unticked.
    const kinds = KINDS.map((k) => ({ ...k, n: count(k.value) })).filter((k) => k.n > 0 || value.has(k.value));
    const chosen = kinds.filter((k) => value.has(k.value));
    const label = chosen.length === 0 ? 'any' : chosen.length <= 2 ? chosen.map((k) => k.label).join(', ') : `${chosen.length} kinds`;

    const toggle = (k: Strength) => {
        const next = new Set(value);
        if (!next.delete(k)) next.add(k);
        onChange(next);
    };

    return (
        <div ref={ref} className="relative">
            <button ref={button} type="button" aria-expanded={open} onClick={() => setOpen((o) => !o)} className={`${quietBtn} ${chosen.length > 0 ? 'text-white ring-emerald-400/45' : ''}`}>
                Evidence: {label}
                <CaretDown className="h-3 w-3 shrink-0" aria-hidden="true" />
            </button>
            {open && (
                <div role="group" aria-label="Kinds of evidence to show" className="absolute left-0 z-20 mt-1.5 w-64 rounded-xl bg-surface-2 p-1.5 shadow-[0_12px_32px_-12px_rgba(0,0,0,0.9)] ring-1 ring-white/10">
                    {kinds.map((k) => (
                        <label key={k.value} className="flex cursor-pointer items-center gap-2.5 rounded-lg px-2.5 py-2 text-sm text-white/85 hover:bg-white/[0.05]">
                            <input type="checkbox" checked={value.has(k.value)} onChange={() => toggle(k.value)} className="h-4 w-4 accent-emerald-500" />
                            {k.label}
                            <span className="ml-auto text-white/60">{k.n}</span>
                        </label>
                    ))}
                    {chosen.length > 0 && (
                        <div className="mt-1 border-t border-white/10 px-1 pb-0.5 pt-2">
                            <button type="button" onClick={() => onChange(new Set())} className={quietBtn}>Show all</button>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
