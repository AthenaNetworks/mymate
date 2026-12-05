import { useEffect, useRef, useState } from 'react';

/**
 * Keyboard handling for a searchable drop-down list (the map switcher, the phone graph picker):
 * ArrowUp/Down move a highlight, Enter picks the highlighted row, the first Esc clears the search
 * and the next closes the list. The highlight only shows once something is typed or an arrow key
 * is used, so a bare Enter on opening doesn't pick anything. Put `onKeyDown` on the search input,
 * hand each row `rowRefs.current[i]`, and reset the highlight (setHighlight(0)) when the search
 * text changes.
 */
export function useListKeys<T>(
    items: T[],
    opts: { open: boolean; query: string; clearQuery: () => void; onPick: (item: T) => void; onClose: () => void },
) {
    const { open, query, clearQuery, onPick, onClose } = opts;
    const [highlight, setHighlight] = useState(0); // index into `items`
    const [navigated, setNavigated] = useState(false); // arrow keys used: show the highlight with no search too
    const rowRefs = useRef<(HTMLElement | null)[]>([]);
    useEffect(() => {
        if (!open) {
            setHighlight(0);
            setNavigated(false);
        }
    }, [open]);

    const hi = Math.min(highlight, Math.max(0, items.length - 1));
    const showHi = query !== '' || navigated;
    useEffect(() => {
        if (open && showHi) rowRefs.current[hi]?.scrollIntoView({ block: 'nearest' });
    }, [open, showHi, hi]);

    function onKeyDown(e: React.KeyboardEvent<HTMLInputElement>) {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (items.length === 0) return;
            setNavigated(true);
            setHighlight((hi + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length);
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (showHi && items[hi] !== undefined) onPick(items[hi]); // nothing typed or picked yet: stay put
        } else if (e.key === 'Escape') {
            // Kept from reaching the page behind (the map canvas uses Esc to clear a selection).
            e.preventDefault();
            e.stopPropagation();
            if (query !== '') {
                clearQuery();
                setHighlight(0);
            } else {
                onClose();
            }
        }
    }

    return { hi, showHi, setHighlight, rowRefs, onKeyDown };
}
