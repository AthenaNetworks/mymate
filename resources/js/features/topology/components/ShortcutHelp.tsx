import { useState } from 'react';
import { Keyboard } from '@phosphor-icons/react';
import { ModalShell } from '../../../components/Dialog';
import { KEYS, KEY_GROUPS, type MapView } from '../lib/shortcuts';
import { isUncovered, useAppKey } from '../../../lib/appKeys';
import { useIsAdmin } from '../../auth/api/auth';

/**
 * `?`: every keyboard shortcut, from the same table the menus take their key hints from
 * (lib/shortcuts), listing only the keys that work in this view: the /map diagram, its geographic
 * mode, the /geo page, or (mounted by AppShell) the Devices or Upgrades page or any other page.
 *
 * `?` is an app-wide key (lib/appKeys), so it also works with focus in the menu or a side panel.
 */
export function ShortcutHelp({ view = 'diagram' }: { view?: MapView }) {
    // Mounted by AppShell off the map pages ('page', or the Devices / Upgrades page's own view).
    const offMap = view === 'page' || view === 'devicesPage' || view === 'upgradesPage';
    const [open, setOpen] = useState(false);
    const isAdmin = useIsAdmin();
    useAppKey((e) => {
        // Not over another dialog: the map (its first `data-map-keys` element), or off the map
        // pages the top bar, must be in view.
        const probe = document.querySelector(offMap ? '.mm-header' : '[data-map-keys]');
        if (e.key !== '?' || open || !isUncovered(probe)) return false;
        setOpen(true);
        return true;
    });
    if (!open) return null;

    return (
        <ModalShell icon={<Keyboard weight="light" className="h-5 w-5" />} title="Keyboard shortcuts" onClose={() => setOpen(false)}>
            <div className="space-y-4">
                {KEY_GROUPS.map((g) => {
                    const ids = g.ids.filter((id) => KEYS[id].views.includes(view) && (isAdmin || !KEYS[id].adminOnly));
                    if (ids.length === 0) return null;
                    return (
                        <section key={g.title}>
                            <h3 className="mb-1.5 text-[10px] font-semibold uppercase tracking-wider text-white/35">{g.title}</h3>
                            <ul className="space-y-1">
                                {ids.map((id) => (
                                    <li key={id} className="flex items-start justify-between gap-3 text-xs text-white/70">
                                        <span>{KEYS[id].label}</span>
                                        <span className="flex shrink-0 gap-1">
                                            {KEYS[id].keys.map((k) => (
                                                <kbd key={k} className="rounded-md bg-white/[0.06] px-1.5 py-0.5 font-mono text-[10px] text-white/85 ring-1 ring-white/10">
                                                    {k}
                                                </kbd>
                                            ))}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    );
                })}
            </div>
            <p className="mt-4 text-[11px] text-white/35">
                {offMap ? 'Keys work anywhere on the page, not while typing or with a dialog open.' : 'Map keys work while the map has focus; Go to and ? work anywhere. None work while typing or with a dialog open.'}
            </p>
        </ModalShell>
    );
}
