import { useState } from 'react';
import { PencilSimple } from '@phosphor-icons/react';
import { useIsAdmin } from '../../auth/api/auth';
import { useSetDeviceNote } from '../../devices/api/updateDevice';
import { pushToast } from '../../../lib/toast';
import { Card, Empty } from './ui';
import type { Device } from '../../../types';

/**
 * The device's free-text note (GitHub #122), eg "moved to the site office, rack 2". Admins edit it,
 * and so does an operator whose role grants `devices.note` for this device (`can.note`).
 */
export function NoteCard({ device }: { device: Device }) {
    const isAdmin = useIsAdmin();
    const canEdit = isAdmin || device.can?.note === true;
    const save = useSetDeviceNote();
    const [draft, setDraft] = useState<string | null>(null);
    const note = device.note ?? '';

    // Nothing to show and nothing they could add: leave the card out.
    if (note === '' && !canEdit) return null;

    function submit() {
        if (draft === null || save.isPending) return;
        const text = draft.trim();
        save.mutate(
            { id: device.id, note: text === '' ? null : text },
            {
                onSuccess: () => setDraft(null),
                onError: () => pushToast({ title: 'Couldn\'t save the note', tone: 'down' }),
            },
        );
    }

    return (
        <Card
            title="Note"
            right={canEdit && draft === null ? (
                <button type="button" onClick={() => setDraft(note)} className="flex items-center gap-1 text-xs text-emerald-300/90 hover:underline">
                    <PencilSimple weight="bold" className="h-3 w-3" /> {note === '' ? 'Add' : 'Edit'}
                </button>
            ) : undefined}
        >
            {draft !== null ? (
                <div className="space-y-2">
                    <textarea
                        autoFocus
                        value={draft}
                        maxLength={5000}
                        rows={4}
                        onChange={(e) => setDraft(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Escape') setDraft(null);
                            if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) submit();
                        }}
                        placeholder="Where it is, who to call, what changed on the last visit"
                        className="w-full resize-y rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none placeholder:text-white/30 focus:ring-2 focus:ring-emerald-400/60"
                    />
                    <div className="flex items-center justify-end gap-2">
                        <button type="button" onClick={() => setDraft(null)} className="rounded-full px-3 py-1.5 text-xs text-white/55 hover:text-white/90">
                            Cancel
                        </button>
                        <button
                            type="button"
                            onClick={submit}
                            disabled={save.isPending}
                            className="rounded-full bg-emerald-500 px-3.5 py-1.5 text-xs font-semibold text-emerald-950 transition hover:bg-emerald-400 disabled:opacity-40"
                        >
                            {save.isPending ? 'Saving...' : 'Save'}
                        </button>
                    </div>
                </div>
            ) : note === '' ? (
                <Empty>No note yet.</Empty>
            ) : (
                <p className="whitespace-pre-wrap break-words text-sm text-white/80">{note}</p>
            )}
        </Card>
    );
}
