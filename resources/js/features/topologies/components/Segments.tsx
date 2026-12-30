/** A row of choices, one of them on. */
export function Segments<T extends string>({ label, value, options, onChange }: { label: string; value: T; options: { value: T; label: string }[]; onChange: (v: T) => void }) {
    return (
        <div role="group" aria-label={label} className="flex w-fit flex-wrap rounded-xl bg-white/[0.04] p-0.5 ring-1 ring-white/10">
            {options.map((o) => (
                <button
                    key={o.value}
                    type="button"
                    aria-pressed={o.value === value}
                    onClick={() => onChange(o.value)}
                    className={`rounded-lg px-3 py-1.5 text-xs transition ${o.value === value ? 'bg-emerald-500/20 font-semibold text-emerald-200' : 'text-white/65 hover:text-white'}`}
                >
                    {o.label}
                </button>
            ))}
        </div>
    );
}
