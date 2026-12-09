import { useState } from 'react';
import { Keyboard } from '@phosphor-icons/react';
import { ModalShell } from '../../../components/Dialog';
import { KEYS, KEY_GROUPS, useMapKeys, type MapView } from '../lib/shortcuts';
import { isUncovered } from '../lib/keyboard';
import { useIsAdmin } from '../../auth/api/auth';

/**
 * `?` on the map view: every keyboard shortcut, from the same table the menus take their key
 * hints from (lib/shortcuts), listing only the keys that work in this view: the /map diagram, its
 * geographic mode, or the /geo page.
 */
export function ShortcutHelp({ view = 'diagram' }: { view?: MapView }) {
    const [open, setOpen] = useState(false);
    const isAdmin = useIsAdmin();
    useMapKeys((e) => {
        // Not over another dialog: the map (its first `data-map-keys` element) must be in view.
        if (e.key !== '?' || open || !isUncovered(document.querySelector('[data-map-keys]'))) return false;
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
            <p className="mt-4 text-[11px] text-white/35">Keys work while the map has focus, not while typing or with a dialog open.</p>
        </ModalShell>
    );
}
