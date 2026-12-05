import { useEffect, useRef, useState } from 'react';
import { CaretRight, GearSix } from '@phosphor-icons/react';
import { useIsAdmin } from '../../auth/api/auth';
import { navigateTo } from '../../../lib/shellStore';
import type { MapTilesMode } from '../../../lib/mapTiles';

const OPTIONS: { id: MapTilesMode; label: string }[] = [
    { id: 'light', label: 'Light' },
    { id: 'dark', label: 'Dark' },
    { id: 'auto', label: 'Theme' },
];

/**
 * The map's settings button: Light, Dark or Theme (follow this browser's theme) tiles, kept in
 * this browser, and on the Geo page the Pulse switch (also per browser; the caller leaves `pulse`
 * out where there are no pulses, or the server has them off). The server's default is selected until the browser picks something else; then
 * Reset appears, on the label's line so the buttons never move. Admins get a link to change the default for everyone. Opens upwards,
 * lined up with whichever side of the map it sits on.
 */
export function MapTilesControl({
    tiles,
    align = 'left',
    pulse,
}: {
    tiles: { effective: MapTilesMode; overridden: boolean; pick: (m: MapTilesMode) => void; reset: () => void };
    align?: 'left' | 'right';
    /** `disabled` while there are no pins to pulse (Devices hidden). */
    pulse?: { on: boolean; onToggle: () => void; disabled?: boolean };
}) {
    const isAdmin = useIsAdmin();
    const [open, setOpen] = useState(false);
    const wrap = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!open) return;
        const onDown = (e: PointerEvent) => {
            if (wrap.current && !wrap.current.contains(e.target as Node)) setOpen(false);
        };
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') setOpen(false);
        };
        document.addEventListener('pointerdown', onDown);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('pointerdown', onDown);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    return (
        <div ref={wrap} className="relative">
            <button
                type="button"
                onClick={() => setOpen((o) => !o)}
                aria-expanded={open}
                aria-label="Map settings"
                title="Map settings"
                className={`grid h-9 w-9 place-items-center rounded-full bg-surface/95 shadow-[0_10px_30px_-10px_rgba(0,0,0,0.9)] ring-1 backdrop-blur-xl transition-colors ${
                    open ? 'text-emerald-300 ring-emerald-400/45' : 'text-white/75 ring-white/15 hover:text-white'
                }`}
            >
                <GearSix weight="bold" className="h-[18px] w-[18px]" />
            </button>

            {open && (
                <div
                    role="dialog"
                    aria-label="Map settings"
                    className={`absolute bottom-[calc(100%+0.6rem)] ${align === 'right' ? 'right-0' : 'left-0'} w-[17rem] max-w-[calc(100vw-1.5rem)] rounded-2xl bg-surface/95 p-3 shadow-[0_30px_80px_-20px_rgba(0,0,0,0.9)] ring-1 ring-white/10 backdrop-blur-xl`}
                >
                    {/* Reset sits on the label's line, so it never moves the buttons under the pointer. */}
                    <div className="mb-2 flex h-4 items-center justify-between gap-2">
                        <span className="text-[11px] font-bold uppercase tracking-wider text-white/55">Map tiles</span>
                        {tiles.overridden && (
                            <button type="button" onClick={tiles.reset} title="Back to the default" className="text-xs font-semibold text-emerald-300 underline hover:text-emerald-200">
                                Reset
                            </button>
                        )}
                    </div>
                    <div role="group" aria-label="Map tiles" className="flex gap-1 rounded-xl bg-white/[0.04] p-1 ring-1 ring-inset ring-white/[0.08]">
                        {OPTIONS.map((o) => {
                            const on = tiles.effective === o.id;
                            return (
                                <button
                                    key={o.id}
                                    type="button"
                                    aria-pressed={on}
                                    onClick={() => tiles.pick(o.id)}
                                    className={`h-8 flex-1 rounded-lg text-[13px] font-semibold transition-colors ${
                                        on ? 'bg-emerald-500 text-emerald-950' : 'text-white/70 hover:bg-white/[0.06] hover:text-white'
                                    }`}
                                >
                                    {o.label}
                                </button>
                            );
                        })}
                    </div>
                    {pulse && (
                        <>
                            <div className="my-3 h-px bg-white/[0.08]" />
                            <div className="mb-2 text-[11px] font-bold uppercase tracking-wider text-white/55">Pulse</div>
                            <div className="flex items-center justify-between gap-3">
                                <span className={`text-[13px] ${pulse.disabled ? 'text-white/40' : 'text-white/85'}`}>Pulse pins on down / up</span>
                                <button
                                    type="button"
                                    role="switch"
                                    aria-checked={pulse.on}
                                    aria-label="Pulse pins on down / up"
                                    title={pulse.disabled ? 'Turn Devices on to see pulses' : 'Pulse a pin or cluster when a device goes down (red) or recovers (green)'}
                                    disabled={pulse.disabled}
                                    onClick={pulse.onToggle}
                                    className={`relative h-[22px] w-[38px] shrink-0 rounded-full transition-colors disabled:cursor-not-allowed disabled:opacity-40 ${pulse.on ? 'bg-emerald-500' : 'bg-white/20'}`}
                                >
                                    <span className={`absolute top-[3px] h-4 w-4 rounded-full bg-white transition-[left] ${pulse.on ? 'left-[19px]' : 'left-[3px]'}`} />
                                </button>
                            </div>
                        </>
                    )}
                    {isAdmin && (
                        <>
                            <div className="my-3 h-px bg-white/[0.08]" />
                            <button
                                type="button"
                                onClick={() => {
                                    setOpen(false);
                                    navigateTo('/settings?tab=geomap');
                                }}
                                className="flex w-full items-center justify-between gap-2 text-left text-xs text-emerald-300 hover:text-emerald-200"
                            >
                                <span>Change the default in Settings › Geo map</span>
                                <CaretRight weight="bold" className="h-3.5 w-3.5 shrink-0" />
                            </button>
                        </>
                    )}
                </div>
            )}
        </div>
    );
}
