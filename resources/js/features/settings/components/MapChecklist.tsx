import { useMaps } from '../../maps/api/maps';

/** Per-map access picker (GitHub #28), shared by the operator, group and role forms. */
export function MapChecklist({ value, onChange }: { value: number[]; onChange: (ids: number[]) => void }) {
    const { data: allMaps } = useMaps();
    return (
        <div className="max-h-40 space-y-1 overflow-y-auto rounded-lg bg-black/20 p-2 ring-1 ring-white/10">
            {(allMaps ?? []).length === 0 && <p className="px-1 text-xs text-white/35">No maps yet.</p>}
            {(allMaps ?? []).map((m) => {
                const on = value.includes(m.id);
                return (
                    <label key={m.id} className="flex cursor-pointer items-center gap-2 px-1 py-0.5 text-xs text-white/70">
                        <input
                            type="checkbox"
                            checked={on}
                            onChange={(e) => onChange(e.target.checked ? [...value, m.id] : value.filter((id) => id !== m.id))}
                            className="h-3.5 w-3.5 rounded border-white/20 bg-white/[0.05] text-emerald-500 focus:ring-emerald-400/60"
                        />
                        {m.parent_map_id ? '- ' : ''}{m.name}
                    </label>
                );
            })}
            <p className="px-1 pt-1 text-[10px] text-white/35">Granting a parent map includes its sub-maps.</p>
        </div>
    );
}
