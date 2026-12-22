import { useState, type FormEvent, type ReactNode } from 'react';
import { pushToast } from '../../../lib/toast';
import { validationMessage } from '../../../lib/apiClient';
import { useMoveDevicesToSite, useSaveSite, useSiteKinds, useSitesPage } from '../api/sites';
import { field, openSites, primaryBtn, quietBtn } from '../lib/ui';

/** What to do with the ticked devices: put them at a site, or make a new site from them. */
export function DeviceBulkBar({
    deviceIds,
    hidden = 0,
    fromSiteId,
    onDone,
    children,
}: {
    deviceIds: number[];
    /** How many of them the list's filters are hiding. */
    hidden?: number;
    /** The site they're at now, which isn't offered as somewhere to move them. */
    fromSiteId?: number;
    onDone: () => void;
    /** Anything else the list can do with them. */
    children?: ReactNode;
}) {
    const { data: allSites } = useSitesPage();
    const sites = allSites?.filter((s) => s.id !== fromSiteId);
    const { data: kinds } = useSiteKinds();
    const move = useMoveDevicesToSite();
    const save = useSaveSite();
    const [siteId, setSiteId] = useState('');
    const [creating, setCreating] = useState(false);
    const [newName, setNewName] = useState('');
    const [kind, setKind] = useState('other');
    const n = deviceIds.length;
    const busy = move.isPending || save.isPending;
    const fail = (err: unknown) => pushToast({ title: 'Couldn\'t place the devices', detail: validationMessage(err), tone: 'down' });

    function moveTo(id: number, label: string, then?: () => void) {
        move.mutate(
            { siteId: id, deviceIds },
            {
                onSuccess: (assigned) => {
                    pushToast({ title: `${fromSiteId ? 'Moved' : 'Put'} ${assigned} ${assigned === 1 ? 'device' : 'devices'} ${fromSiteId ? 'to' : 'at'} ${label}`, tone: 'up' });
                    onDone();
                    then?.();
                },
                onError: fail,
            },
        );
    }

    function createSite(e: FormEvent) {
        e.preventDefault();
        const name = newName.trim();
        if (!name) return;
        save.mutate({ name, kind }, { onSuccess: (site) => moveTo(site.id, site.name, () => openSites({ page: 'site', id: site.id })), onError: fail });
    }

    return (
        <section aria-label="Ticked devices" className="space-y-3 rounded-2xl bg-emerald-500/[0.07] px-4 py-3 ring-1 ring-emerald-400/20">
            <div className="flex flex-wrap items-center gap-3">
                <p className="text-sm font-semibold text-white">
                    {n} {n === 1 ? 'device' : 'devices'} ticked
                    {hidden > 0 && <span className="ml-1 text-xs font-normal text-white/55">({hidden} not shown by the filters)</span>}
                </p>
                <label className="flex items-center gap-2 whitespace-nowrap text-xs text-white/55">
                    {fromSiteId ? 'Move' : 'Put'} {n === 1 ? 'it' : 'them'} {fromSiteId ? 'to' : 'at'}
                    <select value={siteId} onChange={(e) => setSiteId(e.target.value)} className={`${field} w-56 py-1.5`}>
                        <option value="" disabled>Choose a site</option>
                        {sites?.map((s) => <option key={s.id} value={String(s.id)}>{s.name}</option>)}
                    </select>
                </label>
                <button
                    type="button"
                    disabled={!siteId || busy}
                    onClick={() => moveTo(Number(siteId), sites?.find((s) => s.id === Number(siteId))?.name ?? 'the site')}
                    className={primaryBtn}
                >
                    {move.isPending && !creating ? 'Moving…' : 'Move'}
                </button>
                <span className="text-xs text-white/45">or</span>
                <button type="button" onClick={() => setCreating((c) => !c)} aria-expanded={creating} className={quietBtn}>
                    New site from these
                </button>
                {children}
                <button type="button" onClick={onDone} className={`${quietBtn} ml-auto`}>Clear</button>
            </div>
            {creating && (
                <form onSubmit={createSite} className="flex flex-wrap items-end gap-3">
                    <label className="flex min-w-60 flex-1 flex-col gap-1 text-xs text-white/55">
                        Name
                        <input autoFocus value={newName} onChange={(e) => setNewName(e.target.value)} className={field} placeholder="Where are they?" maxLength={255} />
                    </label>
                    <label className="flex w-48 flex-col gap-1 text-xs text-white/55">
                        Kind
                        <select value={kind} onChange={(e) => setKind(e.target.value)} className={field}>
                            {kinds?.map((k) => <option key={k.key} value={k.key}>{k.label}</option>)}
                        </select>
                    </label>
                    <button type="submit" disabled={!newName.trim() || busy} className={primaryBtn}>
                        {busy ? 'Creating…' : `Create and add ${n}`}
                    </button>
                </form>
            )}
        </section>
    );
}
