import { useState } from 'react';
import { ArrowDown, ArrowUp, Buildings, Check, PencilSimple, Plus, Trash, X } from '@phosphor-icons/react';
import { pushToast } from '../../../lib/toast';
import { validationMessage } from '../../../lib/apiClient';
import { useDeleteSiteKind, useOrderSiteKinds, useSaveSiteKind, useSiteKinds, type SiteKind } from '../../sites/api/sites';

const card = 'min-w-0 rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';
const field =
    'w-full rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none placeholder:text-white/30 ' +
    'transition duration-300 ease-fluid focus:bg-white/[0.05] focus:ring-2 focus:ring-emerald-400/60';
const iconBtn = 'grid h-8 w-8 place-items-center rounded-lg text-white/50 transition hover:bg-white/5 hover:text-white disabled:opacity-30 disabled:hover:bg-transparent';

function errorText(err: unknown): string | undefined {
    return validationMessage(err) ?? (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
}

/** The kinds a site can be (Tower, Office ...), for everyone. Renaming one relabels its sites. */
export function SiteKindsSection() {
    const { data: kinds } = useSiteKinds();
    const save = useSaveSiteKind();
    const order = useOrderSiteKinds();
    const del = useDeleteSiteKind();
    const [adding, setAdding] = useState('');
    const [editing, setEditing] = useState<{ id: number; label: string } | null>(null);

    function add(e: React.FormEvent) {
        e.preventDefault();
        if (!adding.trim()) return;
        save.mutate({ label: adding.trim() }, {
            onSuccess: () => setAdding(''),
            onError: (err) => pushToast({ title: 'Couldn\'t add the kind', detail: errorText(err), tone: 'down' }),
        });
    }

    function rename(e: React.FormEvent) {
        e.preventDefault();
        if (!editing?.label.trim()) return;
        save.mutate({ id: editing.id, label: editing.label.trim() }, {
            onSuccess: () => setEditing(null),
            onError: (err) => pushToast({ title: 'Couldn\'t rename the kind', detail: errorText(err), tone: 'down' }),
        });
    }

    function move(i: number, by: -1 | 1) {
        if (!kinds) return;
        const keys = kinds.map((k) => k.key);
        [keys[i], keys[i + by]] = [keys[i + by], keys[i]];
        order.mutate(keys);
    }

    function remove(k: SiteKind) {
        del.mutate(k.id, { onError: (err) => pushToast({ title: `Couldn't remove ${k.label}`, detail: errorText(err), tone: 'down' }) });
    }

    return (
        <section className={`${card} max-w-xl`}>
            <div className="mb-4 flex items-center gap-2">
                <Buildings weight="light" className="h-4 w-4 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Site kinds</h2>
                    <p className="text-xs text-white/45">The kinds a site can be, in the order they're listed. A kind is a label: nothing works differently per kind.</p>
                </div>
            </div>

            <ul className="flex flex-col gap-1">
                {kinds?.map((k, i) => (
                    <li key={k.id} className="flex items-center gap-2 rounded-xl bg-white/[0.02] px-3 py-1.5 ring-1 ring-white/[0.05]">
                        {editing?.id === k.id ? (
                            <form onSubmit={rename} className="flex flex-1 items-center gap-2">
                                <input autoFocus value={editing.label} onChange={(e) => setEditing({ id: k.id, label: e.target.value })} maxLength={40} aria-label="Kind name" className={field} />
                                <button type="submit" aria-label="Save name" className={iconBtn}><Check className="h-4 w-4" /></button>
                                <button type="button" aria-label="Cancel" onClick={() => setEditing(null)} className={iconBtn}><X className="h-4 w-4" /></button>
                            </form>
                        ) : (
                            <>
                                <span className="flex-1 text-sm text-white/85">{k.label}</span>
                                <span className="text-xs text-white/45">{k.site_count} {k.site_count === 1 ? 'site' : 'sites'}</span>
                                <button type="button" aria-label={`Move ${k.label} up`} disabled={i === 0 || order.isPending} onClick={() => move(i, -1)} className={iconBtn}><ArrowUp className="h-4 w-4" /></button>
                                <button type="button" aria-label={`Move ${k.label} down`} disabled={i === kinds.length - 1 || order.isPending} onClick={() => move(i, 1)} className={iconBtn}><ArrowDown className="h-4 w-4" /></button>
                                <button type="button" aria-label={`Rename ${k.label}`} onClick={() => setEditing({ id: k.id, label: k.label })} className={iconBtn}><PencilSimple className="h-4 w-4" /></button>
                                <button
                                    type="button"
                                    aria-label={`Remove ${k.label}`}
                                    title={k.key === 'other' ? 'Other is the fallback kind' : k.site_count ? 'Give its sites another kind first' : 'Remove'}
                                    disabled={k.key === 'other' || k.site_count > 0 || del.isPending}
                                    onClick={() => remove(k)}
                                    className={`${iconBtn} hover:text-rose-300`}
                                >
                                    <Trash className="h-4 w-4" />
                                </button>
                            </>
                        )}
                    </li>
                ))}
            </ul>

            <form onSubmit={add} className="mt-3 flex items-center gap-2">
                <input value={adding} onChange={(e) => setAdding(e.target.value)} maxLength={40} placeholder="New kind, eg Job site" aria-label="New kind" className={field} />
                <button type="submit" disabled={!adding.trim() || save.isPending} className="inline-flex shrink-0 items-center gap-1.5 rounded-full bg-white/[0.04] px-3 py-2 text-xs font-medium text-white/75 ring-1 ring-white/10 transition hover:text-white disabled:opacity-40">
                    <Plus weight="bold" className="h-3.5 w-3.5" /> Add
                </button>
            </form>
        </section>
    );
}
