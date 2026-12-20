import { useEffect } from 'react';
import { ChartBar } from '@phosphor-icons/react';
import { mapAvailabilityPath, navigateTo, useActiveMapId } from '../../../lib/shellStore';
import { useCurrentUser } from '../../auth/api/auth';
import { useMaps } from '../api/maps';

/** Whether this operator may open availability reports (they show Outages data, so the same grant). */
export function useCanViewAvailability(): boolean {
    const { data: me } = useCurrentUser();
    return me !== undefined && me !== null && me.can_view_outages !== false;
}

/** Open the availability report for a map. */
export function openMapAvailability(mapId: number, name?: string): void {
    navigateTo(mapAvailabilityPath(mapId, name));
}

function typing(target: EventTarget | null): boolean {
    return target instanceof HTMLElement && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName));
}

/**
 * The map toolbar's way into the open map's availability report, beside the map switcher. Also
 * listens for A (no modifiers, not while typing or with a dialog open) to open it from the keyboard.
 * Hidden for operators who can't see outages.
 */
export function MapAvailabilityButton() {
    const mapId = useActiveMapId();
    const { data: maps } = useMaps();
    const allowed = useCanViewAvailability();
    const name = maps?.find((m) => m.id === mapId)?.name;

    useEffect(() => {
        if (!allowed || mapId === null) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key !== 'a' && e.key !== 'A') return;
            if (e.ctrlKey || e.metaKey || e.altKey || e.shiftKey || e.repeat || e.defaultPrevented || typing(e.target)) return;
            if (document.querySelector('[role="dialog"], [aria-modal="true"]')) return;
            e.preventDefault();
            openMapAvailability(mapId, name);
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [allowed, mapId, name]);

    if (!allowed || mapId === null) return null;
    return (
        <button
            type="button"
            onClick={() => openMapAvailability(mapId, name)}
            title="Availability report for this map (A)"
            aria-keyshortcuts="A"
            className="pointer-events-auto flex items-center gap-1.5 rounded-full bg-surface/80 px-3 py-1.5 text-[11px] font-medium text-white/65 ring-1 ring-white/10 backdrop-blur-xl transition-colors hover:text-white/90"
        >
            <ChartBar weight="bold" className="h-3.5 w-3.5 text-emerald-300" />
            <span className="hidden sm:inline">Availability</span>
        </button>
    );
}
