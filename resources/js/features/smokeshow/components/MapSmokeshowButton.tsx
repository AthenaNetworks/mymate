import { useEffect } from 'react';
import { Wind } from '@phosphor-icons/react';
import { toCombination } from '../../../lib/scope';
import { navigateTo, useActiveMapId } from '../../../lib/shellStore';
import type { NetworkMap } from '../../../types';
import { useMaps } from '../../maps/api/maps';
import { readState, sameScope, showQuery } from '../lib/smokeshowStore';

/**
 * Open Smokeshow on a map's devices. It's an ordinary smokeshow link, so nothing is saved unless
 * the operator asks to; one they already saved with the same filter opens instead.
 */
export function openMapSmokeshow(map: NetworkMap): void {
    // A map of maps has no devices of its own, so show the ones on the maps under it.
    const scope = toCombination({ type: 'combination', include: { map_ids: [map.id], submaps: map.device_count === 0 } });
    const show = readState().shows.find((s) => sameScope(s.scope, scope)) ?? { id: 'link', name: map.name, scope };
    navigateTo(`/smokeshow?${new URLSearchParams(showQuery(show))}`);
}

function typing(target: EventTarget | null): boolean {
    return target instanceof HTMLElement && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName));
}

/**
 * The map toolbar's way to smoke graphs of the open map's devices. L (for latency) opens them from
 * the keyboard: no modifiers, not while typing or with a dialog open.
 */
export function MapSmokeshowButton() {
    const mapId = useActiveMapId();
    const { data: maps } = useMaps();
    const map = maps?.find((m) => m.id === mapId);
    useEffect(() => {
        if (!map) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key.toLowerCase() !== 'l') return;
            if (e.ctrlKey || e.metaKey || e.altKey || e.shiftKey || e.repeat || e.defaultPrevented || typing(e.target)) return;
            if (document.querySelector('[role="dialog"], [aria-modal="true"]')) return;
            e.preventDefault();
            openMapSmokeshow(map);
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [map]);

    if (!map) return null;
    return (
        <button
            type="button"
            onClick={() => openMapSmokeshow(map)}
            title="Smoke graphs of latency and packet loss for this map's devices (L)"
            aria-keyshortcuts="L"
            aria-label="Smokeshow"
            className="pointer-events-auto flex items-center gap-1.5 rounded-full bg-surface/80 px-3 py-1.5 text-[11px] font-medium text-white/65 ring-1 ring-white/10 backdrop-blur-xl transition-colors hover:text-white/90"
        >
            <Wind weight="bold" className="h-3.5 w-3.5 text-emerald-300" />
            <span className="hidden sm:inline">Smokeshow</span>
        </button>
    );
}
