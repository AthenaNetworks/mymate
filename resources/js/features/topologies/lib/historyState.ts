import { useCallback, useRef, useState } from 'react';

// How a page was left, kept with its entry in the browser's history: opening a device and coming
// Back finds it as it was, while following a link to it starts afresh.

export const keptInHistory = <T>(key: string): T | undefined => (window.history.state as Record<string, T> | null)?.[key];

export function keepInHistory(key: string, value: unknown): void {
    window.history.replaceState({ ...(window.history.state as object | null), [key]: value }, '');
}

/** useState, but Back returns to the value it was left with. The value has to survive structuredClone (Sets do). */
export function useHistoryState<T>(key: string, initial: T): [T, (next: T | ((was: T) => T)) => void] {
    const [value, setValue] = useState<T>(() => keptInHistory<T>(key) ?? initial);
    const latest = useRef(value);
    const set = useCallback((next: T | ((was: T) => T)) => {
        latest.current = typeof next === 'function' ? (next as (was: T) => T)(latest.current) : next;
        keepInHistory(key, latest.current);
        setValue(latest.current);
    }, [key]);
    return [value, set];
}
