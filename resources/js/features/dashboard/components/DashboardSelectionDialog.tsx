import { useEffect } from 'react';
import { createPortal } from 'react-dom';
import { SlidersHorizontal, X } from '@phosphor-icons/react';
import { ScopeEditor } from '../../../components/ScopeEditor';
import { setDashboardCycleS, setDashboardScope, useDashboardCycleS, useDashboardScope } from '../../../lib/shellStore';

/**
 * "Edit selection" on the dashboard: which devices the card grid shows, with the same include /
 * exclude editor as alert policies (ScopeEditor), plus the auto-cycle interval.
 *
 * Changes apply as they're made (the grid behind updates), so there's Done rather than Save.
 * The count in the footer is the dashboard's own, from the device list, which respects what a
 * restricted operator can see; the editor's own "Matches N devices" preview is left out (it's
 * admin-only and counts the whole fleet).
 *
 * A centred dialog from `sm` up; on a phone a sheet along the bottom, whose middle scrolls while
 * the title and Done stay put.
 */
export function DashboardSelectionDialog({ total, onClose }: { total: number | null; onClose: () => void }) {
    const scope = useDashboardScope();
    const cycleS = useDashboardCycleS();

    // Escape closes, regardless of focus. Caught in the capture phase and stopped there, so it
    // closes just the dialog: in wallboard mode the shell's own Esc listener would otherwise
    // leave wallboard too.
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key !== 'Escape') return;
            e.stopPropagation();
            onClose();
        };
        window.addEventListener('keydown', onKey, true);
        return () => window.removeEventListener('keydown', onKey, true);
    }, [onClose]);

    return createPortal(
        <div className="fixed inset-0 z-50 flex items-end justify-center sm:items-start sm:p-4 sm:pt-[8vh]">
            <div className="absolute inset-0 bg-black/60 backdrop-blur-sm" onClick={onClose} />

            <section
                role="dialog"
                aria-modal="true"
                aria-label="Dashboard devices"
                className="animate-rise relative flex max-h-[calc(100dvh-3rem)] w-full flex-col rounded-t-[1.5rem] bg-surface shadow-[0_30px_80px_-20px_rgba(0,0,0,0.9)] ring-1 ring-white/10 sm:max-h-[85vh] sm:max-w-lg sm:rounded-[1.5rem]"
            >
                <div className="mx-auto mt-2 h-1 w-10 shrink-0 rounded-full bg-white/20 sm:hidden" />
                <header className="flex shrink-0 items-center justify-between gap-3 py-2 pl-5 pr-2 sm:px-6 sm:pb-3 sm:pt-5">
                    <div className="flex items-center gap-3">
                        <span className="grid h-9 w-9 place-items-center rounded-xl bg-emerald-500/15 text-emerald-300 ring-1 ring-emerald-400/20">
                            <SlidersHorizontal weight="light" className="h-5 w-5" />
                        </span>
                        <h2 className="text-base font-bold tracking-tight text-white">Dashboard devices</h2>
                    </div>
                    <button
                        onClick={onClose}
                        aria-label="Close"
                        className="grid h-11 w-11 place-items-center rounded-lg text-white/40 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-white/80 sm:h-8 sm:w-8"
                    >
                        <X weight="bold" className="h-4 w-4" />
                    </button>
                </header>

                <div className="min-h-0 flex-1 space-y-4 overflow-y-auto overscroll-contain px-5 pb-4 sm:px-6">
                    <ScopeEditor scope={scope ?? { type: 'all' }} onChange={setDashboardScope} preview={false} heading="Show" />
                    <label className="flex items-center gap-2 px-1 text-xs text-white/55 max-sm:text-sm">
                        Auto-cycle every
                        <input
                            type="number"
                            min={2}
                            max={120}
                            value={cycleS}
                            onChange={(e) => setDashboardCycleS(Number(e.target.value))}
                            className="w-16 rounded-lg bg-white/[0.04] px-2 py-1 text-right font-mono text-xs text-white ring-1 ring-white/10 outline-none focus:ring-emerald-400/50 max-sm:h-10 max-sm:text-sm"
                        />
                        seconds
                    </label>
                </div>

                <footer className="flex shrink-0 items-center justify-between gap-3 border-t border-white/10 px-5 pb-[max(1.25rem,env(safe-area-inset-bottom))] pt-3 sm:px-6 sm:pb-4">
                    <span className="text-xs text-white/55 max-sm:text-sm">
                        {total === null ? 'Counting...' : `Shows ${total} device${total === 1 ? '' : 's'}`}
                    </span>
                    <div className="flex items-center gap-1">
                        {scope !== null && (
                            <button
                                onClick={() => setDashboardScope(null)}
                                title="Show every device again"
                                className="h-11 rounded-full px-3 text-sm text-white/55 transition-colors hover:text-white/90 sm:h-9"
                            >
                                Reset
                            </button>
                        )}
                        <button
                            onClick={onClose}
                            className="h-11 rounded-full bg-emerald-500 px-5 text-sm font-semibold text-emerald-950 transition-colors hover:bg-emerald-400 sm:h-9"
                        >
                            Done
                        </button>
                    </div>
                </footer>
            </section>
        </div>,
        document.body,
    );
}
