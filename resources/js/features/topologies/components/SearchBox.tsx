import { useEffect, useRef } from 'react';
import { MagnifyingGlass, X } from '@phosphor-icons/react';

/**
 * The search beside the tabs. `/` goes to it from anywhere on the page; Esc clears and leaves it, and
 * Enter leaves it with the text kept. `off`: why it can't be used here. The text is kept for later.
 */
export function SearchBox({ value, onChange, placeholder, off }: { value: string; onChange: (v: string) => void; placeholder: string; off?: string }) {
    const input = useRef<HTMLInputElement>(null);
    const disabled = off !== undefined;

    useEffect(() => {
        if (disabled) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key !== '/' || e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey) return;
            if ((e.target as HTMLElement).closest?.('input:not([type=checkbox]), textarea, select, [contenteditable=true]') || document.querySelector('[role=dialog], [role=menu]')) return;
            e.preventDefault(); // keeps the / out of the box, and Firefox's quick find away
            input.current?.focus();
            input.current?.select();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [disabled]);

    return (
        <div className="relative w-full sm:w-72">
            <MagnifyingGlass weight="bold" aria-hidden="true" className={`pointer-events-none absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 ${disabled ? 'text-white/30' : 'text-white/55'}`} />
            <input
                ref={input}
                type="search"
                value={disabled ? '' : value}
                disabled={disabled}
                onChange={(e) => onChange(e.target.value)}
                onKeyDown={(e) => {
                    if (e.key === 'Escape') onChange('');
                    else if (e.key !== 'Enter') return;
                    e.preventDefault();
                    e.stopPropagation(); // Esc does nothing else on the page
                    e.currentTarget.blur();
                }}
                placeholder={off ?? placeholder}
                aria-label={off ?? `Search this list: ${placeholder}`}
                autoComplete="off"
                spellCheck={false}
                maxLength={100}
                className="w-full rounded-xl bg-white/[0.04] py-2 pl-8 pr-8 text-base text-white outline-none ring-1 ring-white/10 transition placeholder:text-white/50 focus:ring-emerald-400/45 disabled:cursor-not-allowed disabled:bg-white/[0.02] disabled:ring-white/[0.06] sm:text-xs [&::-webkit-search-cancel-button]:hidden"
            />
            {!disabled && value !== '' && (
                <button
                    type="button"
                    aria-label="Clear the search"
                    onClick={() => {
                        onChange('');
                        input.current?.focus();
                    }}
                    className="absolute right-1.5 top-1/2 -translate-y-1/2 rounded-lg p-1.5 text-white/55 hover:text-white"
                >
                    <X weight="bold" className="h-3 w-3" />
                </button>
            )}
        </div>
    );
}
