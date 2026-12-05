import { useEffect, useState } from 'react';
import { useMapTilesSetting, useUpdateMapTilesSetting } from '../api/mapTiles';
import type { MapTilesMode } from '../../../lib/mapTiles';
import { pushToast } from '../../../lib/toast';

const card = 'min-w-0 rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';

const NAMES: Record<MapTilesMode, string> = { auto: 'Follow the theme', light: 'Always light', dark: 'Always dark' };
const DESCS: Record<MapTilesMode, string> = {
    auto: 'Dark tiles in the dark theme, light tiles in the light theme.',
    light: 'Light tiles whatever the theme.',
    dark: 'Dark tiles whatever the theme. Good for NOC wallboards.',
};
const THUMBS: Record<MapTilesMode, string> = {
    auto: 'linear-gradient(90deg, #f2efe9 0 50%, #1c1a16 50% 100%)',
    light: 'linear-gradient(135deg, #aad3df 0 35%, #f2efe9 35% 100%)',
    dark: 'linear-gradient(135deg, #223e47 0 35%, #1c1a16 35% 100%)',
};
const MODES: MapTilesMode[] = ['auto', 'light', 'dark'];

/**
 * The default look of the map tiles for everyone: the Geo page, geographic mode and shared
 * wallboards. Seeded from MYMATE_MAP_TILES; an admin's choice here replaces it until they go back
 * to the environment default. Each browser can still pick its own from the map's settings button.
 */
export function MapTilesSection() {
    const { data } = useMapTilesSetting();
    const update = useUpdateMapTilesSetting();
    const [chosen, setChosen] = useState<MapTilesMode | null>(null);

    useEffect(() => {
        if (data) setChosen(data.tiles);
    }, [data]);

    const env = data?.environment_default ?? 'auto';
    const current = chosen ?? data?.tiles ?? env;
    const dirty = !!data && current !== data.tiles;

    function save(tiles: MapTilesMode | null) {
        update.mutate(tiles, {
            onSuccess: (d) => pushToast({ title: `Map tiles: ${NAMES[d.tiles].toLowerCase()} for everyone`, tone: 'info' }),
            onError: () => pushToast({ title: "Couldn't save the map tiles", tone: 'down' }),
        });
    }

    return (
        <section className={card}>
            <h2 className="mb-1 text-sm font-bold text-white">Map tiles</h2>
            <p className="mb-4 text-xs text-white/40">The default look of the map tiles for everyone: the Geo page, geographic mode and wallboards.</p>

            <div role="radiogroup" aria-label="Default map tiles" className="space-y-1.5">
                {MODES.map((id) => {
                    const on = current === id;
                    return (
                        <button
                            key={id}
                            type="button"
                            role="radio"
                            aria-checked={on}
                            onClick={() => setChosen(id)}
                            className={`flex w-full items-center gap-3 rounded-xl p-2.5 text-left ring-1 ring-inset transition-colors ${
                                on ? 'bg-emerald-500/10 ring-emerald-400/50' : 'bg-white/[0.02] ring-white/[0.06] hover:bg-white/[0.04]'
                            }`}
                        >
                            <span aria-hidden="true" className="h-9 w-14 shrink-0 rounded-lg ring-1 ring-inset ring-white/15" style={{ background: THUMBS[id] }} />
                            <span className="min-w-0 flex-1">
                                <span className="block text-sm font-semibold text-white">
                                    {NAMES[id]}
                                    {id === env && <span className="font-normal text-white/50"> (environment default)</span>}
                                </span>
                                <span className="block text-xs text-white/50">{DESCS[id]}</span>
                            </span>
                            <span
                                aria-hidden="true"
                                className={`h-4 w-4 shrink-0 rounded-full ${on ? 'shadow-[inset_0_0_0_5px_#34d399]' : 'shadow-[inset_0_0_0_2px_rgba(255,255,255,0.35)]'}`}
                            />
                        </button>
                    );
                })}
            </div>

            {data && (
                <div className="mt-3.5 rounded-xl bg-white/[0.03] px-3 py-2.5 text-xs leading-relaxed text-white/60">
                    <div>
                        Environment default: <code className="text-white">MYMATE_MAP_TILES={env}</code> ({NAMES[env].toLowerCase()})
                    </div>
                    {data.overridden ? (
                        <div className="flex flex-wrap items-baseline gap-2">
                            <span className="text-amber-300">Overridden here: everyone gets {NAMES[data.tiles].toLowerCase()}.</span>
                            <button type="button" disabled={update.isPending} onClick={() => save(null)} className="text-emerald-300 underline hover:text-emerald-200 disabled:opacity-40">
                                Use the environment default
                            </button>
                        </div>
                    ) : (
                        <div>Matches the environment default.</div>
                    )}
                </div>
            )}

            <div className="mt-4 flex justify-end">
                <button
                    onClick={() => save(current)}
                    disabled={update.isPending || !dirty}
                    className="rounded-full bg-emerald-500 px-5 py-2 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {update.isPending ? 'Saving...' : 'Save'}
                </button>
            </div>
        </section>
    );
}
