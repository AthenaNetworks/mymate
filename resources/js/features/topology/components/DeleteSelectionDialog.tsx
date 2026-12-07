import { useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { EyeSlash, TrashSimple } from '@phosphor-icons/react';
import { ModalShell, cancelBtn } from '../../../components/Dialog';
import { apiClient } from '../../../lib/apiClient';
import { pushToast } from '../../../lib/toast';
import { selectDevice } from '../../../lib/shellStore';
import { deviceKeys } from '../../devices/api/getDevices';
import { linkKeys } from '../api/getLinks';
import { mapKeys } from '../../maps/api/maps';

/**
 * What Backspace / Delete on a map selection is about to do. Built by the canvas from the
 * selection: `links` are device links selected on their own; `attachedLinks` are the other device
 * links drawn to the selected devices (a box selection sweeps these up, and a single card doesn't
 * select them at all), which only go when asked.
 */
export type DeletePlan = {
    mapId: number;
    /** remove: devices come off this map (Backspace); delete: devices are deleted everywhere (Delete). */
    mode: 'remove' | 'delete';
    devices: { id: number; name: string }[];
    notes: number[];
    links: number[];
    mapLinks: number[];
    attachedLinks: number[];
};

const plural = (n: number, one: string, many = `${one}s`) => `${n} ${n === 1 ? one : many}`;
const NAMES_SHOWN = 6;

/**
 * One confirmation for a whole selection (devices, notes, links), counting each kind, then doing
 * all of it. Backspace takes devices off this map (they stay monitored); Delete deletes them
 * everywhere, with their links and history. Notes and links are deleted either way. The links
 * attached to removed devices stay unless "Also delete" is ticked, so a slip of the key can't
 * take a device's wiring with it.
 *
 * Each item is its own request; failures are counted and reported, not fatal to the rest.
 */
export function DeleteSelectionDialog({ plan, onClose }: { plan: DeletePlan; onClose: () => void }) {
    const qc = useQueryClient();
    const [alsoLinks, setAlsoLinks] = useState(false);
    const [busy, setBusy] = useState(false);

    const { mode, devices, notes, links, mapLinks, attachedLinks } = plan;
    const total = devices.length + notes.length + links.length + mapLinks.length;
    const deletesSomething = mode === 'delete' ? total > 0 : notes.length + links.length + mapLinks.length > 0 || (alsoLinks && attachedLinks.length > 0);
    const onlyDevices = devices.length === total;

    const deleted = [
        notes.length > 0 && plural(notes.length, 'note'),
        links.length > 0 && plural(links.length, 'link'),
        mapLinks.length > 0 && plural(mapLinks.length, 'map link'),
    ].filter(Boolean) as string[];

    const title =
        devices.length === 0
            ? `Delete ${deleted.join(', ')}?`
            : mode === 'remove'
              ? onlyDevices
                  ? `Remove ${plural(devices.length, 'device')} from this map?`
                  : `Remove and delete ${plural(total, 'item')}?`
              : `Delete ${onlyDevices ? plural(devices.length, 'device') : plural(total, 'item')}?`;

    const names = devices.slice(0, NAMES_SHOWN).map((d) => d.name);
    const more = devices.length - names.length;

    async function run() {
        setBusy(true);
        const { mapId } = plan;
        const del = (url: string) => apiClient.delete(url);
        const linkIds = mode === 'remove' && alsoLinks ? [...links, ...attachedLinks] : links;
        // Links first, then notes, then the devices - so a link isn't asked for after its device
        // (and with it the link) is already gone.
        const stage = async (urls: string[]) => (await Promise.allSettled(urls.map(del))).filter((r) => r.status === 'rejected').length;
        let failed = 0;
        failed += await stage(linkIds.map((id) => `/links/${id}`));
        failed += await stage(mapLinks.map((id) => `/maps/${mapId}/map-links/${id}`));
        failed += await stage(notes.map((id) => `/maps/${mapId}/notes/${id}`));
        failed += await stage(devices.map((d) => (mode === 'delete' ? `/devices/${d.id}` : `/maps/${mapId}/devices/${d.id}`)));
        qc.invalidateQueries({ queryKey: mapKeys.all });
        qc.invalidateQueries({ queryKey: linkKeys.all });
        qc.invalidateQueries({ queryKey: deviceKeys.all });
        if (devices.length > 0) selectDevice(null); // the inspector would otherwise show a device that's gone
        const count = linkIds.length + mapLinks.length + notes.length + devices.length;
        pushToast(
            failed > 0
                ? { title: `Couldn't finish ${failed} of ${count}`, detail: `${count - failed} done.`, tone: 'down' }
                : { title: mode === 'remove' && onlyDevices ? `Removed ${plural(devices.length, 'device')} from this map` : `Done: ${plural(count, 'item')}`, tone: 'info' },
        );
        onClose();
    }

    return (
        <ModalShell
            icon={mode === 'remove' && onlyDevices ? <EyeSlash weight="light" className="h-5 w-5" /> : <TrashSimple weight="light" className="h-5 w-5" />}
            title={title}
            onClose={onClose}
        >
            <div className="space-y-4 text-sm leading-relaxed text-white/60">
                <ul className="space-y-1.5">
                    {devices.length > 0 && (
                        <li>
                            {mode === 'remove' ? (
                                <>
                                    <span className="font-semibold text-white/85">Remove from this map:</span> {plural(devices.length, 'device')}. They stay
                                    monitored, keep their history and stay on any other maps.
                                </>
                            ) : (
                                <>
                                    <span className="font-semibold text-rose-300">Delete everywhere:</span> {plural(devices.length, 'device')}. They stop
                                    being monitored, and their interfaces, links, map placements and history are removed.
                                </>
                            )}
                            <span className="mt-0.5 block truncate text-xs text-white/40">
                                {names.join(', ')}
                                {more > 0 && ` and ${more} more`}
                            </span>
                        </li>
                    )}
                    {deleted.length > 0 && (
                        <li>
                            <span className="font-semibold text-white/85">Delete:</span> {deleted.join(', ')}.
                        </li>
                    )}
                </ul>
                {mode === 'remove' && attachedLinks.length > 0 && (
                    <label className="flex cursor-pointer items-start gap-2 text-white/70">
                        <input type="checkbox" checked={alsoLinks} onChange={(e) => setAlsoLinks(e.target.checked)} className="mt-1 accent-rose-400" />
                        <span>
                            Also delete the {plural(attachedLinks.length, 'link')} attached to {devices.length === 1 ? 'it' : 'them'} on this map
                        </span>
                    </label>
                )}
                <p className="text-xs text-white/40">{deletesSomething ? "Deleting can't be undone." : 'Add them back to the map at any time.'}</p>
                <div className="flex items-center justify-end gap-2">
                    <button onClick={onClose} className={cancelBtn}>
                        Cancel
                    </button>
                    <button
                        onClick={() => void run()}
                        disabled={busy}
                        className={`rounded-full px-5 py-2 text-sm font-semibold transition-all duration-300 ease-fluid active:scale-[0.98] disabled:opacity-40 ${
                            deletesSomething
                                ? 'bg-rose-500 text-white shadow-[0_8px_24px_-8px_rgba(244,63,94,0.6)] hover:bg-rose-400'
                                : 'bg-emerald-500 text-emerald-950 shadow-[0_8px_24px_-8px_rgba(16,185,129,0.6)] hover:bg-emerald-400'
                        }`}
                    >
                        {busy ? 'Working...' : mode === 'delete' || devices.length === 0 ? 'Delete' : deletesSomething ? 'Remove and delete' : 'Remove from map'}
                    </button>
                </div>
            </div>
        </ModalShell>
    );
}
