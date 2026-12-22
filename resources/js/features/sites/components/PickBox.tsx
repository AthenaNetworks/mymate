import { useEffect, useRef } from 'react';

/** A tick box for a table row, or its heading; `mixed` when only some of the rows are ticked. */
export function PickBox({ checked, mixed = false, onChange, label }: { checked: boolean; mixed?: boolean; onChange: () => void; label: string }) {
    const ref = useRef<HTMLInputElement>(null);
    useEffect(() => {
        if (ref.current) ref.current.indeterminate = mixed;
    }, [mixed]);
    return <input ref={ref} type="checkbox" checked={checked} onChange={onChange} aria-label={label} className="h-4 w-4 cursor-pointer accent-emerald-500 [color-scheme:dark]" />;
}
