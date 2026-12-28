import { useState } from 'react';
import { ScopeEditor } from '../../../components/ScopeEditor';
import { useDebounced, useDeviceList, useDeviceStats } from '../../devices/api/getDevices';
import { cleanName, readScope, type Smokeshow } from '../lib/smokeshowStore';
import { toCombination, type FullScope } from '../../../lib/scope';

/** Name a smokeshow and choose its devices, with the same filter as alert policies. */
export function SmokeshowEditor({ initial, onSave, onCancel }: { initial: Smokeshow | null; onSave: (name: string, scope: FullScope) => void; onCancel: () => void }) {
    const [name, setName] = useState(initial?.name ?? '');
    const [draft, setDraft] = useState<FullScope>(() => toCombination(initial?.scope));
    const scope = readScope(draft); // null until something is chosen: an empty filter means every device
    const ready = cleanName(name) !== '' && scope !== null;

    return (
        <form
            className="max-w-3xl space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                if (ready) onSave(cleanName(name), scope);
            }}
        >
            <label className="block space-y-1.5">
                <span className="text-sm text-white/70">Name</span>
                <input
                    autoFocus
                    value={name}
                    maxLength={80}
                    onChange={(e) => setName(e.target.value)}
                    placeholder="Jobsite links"
                    className="w-full rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white outline-none ring-1 ring-white/10 focus:ring-2 focus:ring-emerald-400/60 max-sm:text-base"
                />
            </label>
            <ScopeEditor scope={draft} onChange={(s) => setDraft(toCombination(s))} preview={false} heading="Devices to show" hint="Choose at least one type, map or device" />
            <Matches scope={scope} />
            <div className="flex justify-end gap-2">
                <button type="button" onClick={onCancel} className="rounded-full px-4 py-2 text-sm text-white/60 ring-1 ring-white/10 hover:text-white/90">
                    Cancel
                </button>
                <button type="submit" disabled={!ready} className="rounded-full bg-emerald-500 px-5 py-2 text-sm font-semibold text-emerald-950 hover:bg-emerald-400 disabled:opacity-40">
                    Save
                </button>
            </div>
        </form>
    );
}

/** How many devices the filter covers. The device list counts them, so any operator can see it. */
function Matches({ scope }: { scope: FullScope | null }) {
    const json = useDebounced(JSON.stringify(scope));
    const asked = readScope(JSON.parse(json));
    const { data, isPlaceholderData } = useDeviceList({ scope: asked ?? undefined, fields: 'summary', per_page: 1 }, { enabled: asked !== null });
    const { data: stats } = useDeviceStats();
    if (!scope) return <p className="px-1 text-sm text-white/45">No devices chosen yet.</p>;
    if (!data || isPlaceholderData || json !== JSON.stringify(scope)) return <p className="px-1 text-sm text-white/45">Counting devices...</p>;
    if (data.meta.total === 0) return <p className="px-1 text-sm text-amber-300/80">Matches no devices.</p>;
    return (
        <p className="px-1 text-sm text-white/60">
            Matches <span className="font-semibold text-white/90">{data.meta.total}</span>
            {stats ? ` of ${stats.total}` : ''} devices
        </p>
    );
}
