import { createContext, useContext } from 'react';

/** What's searched for, cleaned. Texts in a list below it mark where it occurs. */
export const SearchText = createContext('');

/**
 * A text with what's searched for marked. `whole` is the line it's part of, starting at `from`, so a
 * search such as "bay 1 port 14" is marked across a link and the text beside it.
 */
export function Hits({ text, whole = text, from = 0 }: { text: string; whole?: string; from?: number }) {
    const q = useContext(SearchText);
    if (q === '' || !whole.toLowerCase().includes(q)) return text;
    const out: React.ReactNode[] = [];
    const line = whole.toLowerCase();
    let done = 0;
    for (let at = line.indexOf(q); at >= 0; at = line.indexOf(q, at + q.length)) {
        const start = Math.max(done, at - from);
        const end = Math.min(text.length, at + q.length - from);
        if (end <= start) continue;
        out.push(text.slice(done, start), <mark key={at} className="rounded-[3px] bg-emerald-500/30 text-white">{text.slice(start, end)}</mark>);
        done = end;
    }
    return <>{out}{text.slice(done)}</>;
}
