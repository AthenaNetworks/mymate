import { useState } from 'react';
import { X } from '@phosphor-icons/react';
import { DevicePicker } from '../../../components/DevicePicker';
import { Toggle } from '../../../components/Toggle';
import { validationMessage } from '../../../lib/apiClient';
import { pushToast } from '../../../lib/toast';
import type { AlertConditionType } from '../../../types';
import { useSuppressDevices, useSuppressionDefaults } from '../api/alertSuppressions';
import { DurationField, label, primaryBtn, quietBtn, smallField, TypesField } from './suppressionFields';

/**
 * Suppress alerts for one or several devices, with one duration and reason. Given `deviceIds`
 * (a selection on the Devices page) it covers those; otherwise it has its own device picker.
 */
export function SuppressDevicesForm({ deviceIds, onDone }: { deviceIds?: number[]; onDone: () => void }) {
    const { data: defaults } = useSuppressionDefaults();
    const save = useSuppressDevices();
    const [picked, setPicked] = useState<{ id: number; name: string }[]>([]);
    const [minutes, setMinutes] = useState(240);
    const [reason, setReason] = useState('');
    const [types, setTypes] = useState<AlertConditionType[] | null>(null); // null = untouched, so the defaults
    const [outage, setOutage] = useState(true);

    const ids = deviceIds ?? picked.map((d) => d.id);
    const shown = types ?? defaults?.conditions ?? [];
    const ready = ids.length > 0 && minutes > 0 && reason.trim() !== '' && shown.length > 0 && !save.isPending;

    function submit() {
        save.mutate(
            { device_ids: ids, minutes, reason: reason.trim(), conditions: types, outage_alert: outage },
            {
                onSuccess: (r) => {
                    pushToast({
                        title: `Alerts suppressed for ${r.added} device${r.added === 1 ? '' : 's'}`,
                        detail:
                            r.skipped.length > 0
                                ? `${r.skipped.length} skipped, not being monitored: ${r.skipped.slice(0, 3).map((s) => s.name).join(', ')}${r.skipped.length > 3 ? ', ...' : ''}`
                                : undefined,
                        tone: 'info',
                    });
                    onDone();
                },
                onError: (e) => pushToast({ title: "Couldn't suppress alerts", detail: validationMessage(e), tone: 'down' }),
            },
        );
    }

    return (
        <form
            className="space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                if (ready) submit();
            }}
        >
            {!deviceIds && (
                <div>
                    <span className={label}>Devices</span>
                    {picked.length > 0 && (
                        <div className="mb-2 flex flex-wrap gap-1.5">
                            {picked.map((d) => (
                                <span key={d.id} className="flex items-center gap-1 rounded-full bg-white/5 py-1 pl-3 pr-1.5 text-xs text-white/80 ring-1 ring-white/10">
                                    {d.name}
                                    <button type="button" aria-label={`Remove ${d.name}`} onClick={() => setPicked(picked.filter((p) => p.id !== d.id))} className="rounded-full p-0.5 text-white/40 hover:text-white">
                                        <X weight="bold" className="h-3 w-3" />
                                    </button>
                                </span>
                            ))}
                        </div>
                    )}
                    <DevicePicker
                        value={null}
                        params={{ monitored: true }}
                        placeholder={picked.length > 0 ? 'Add another device' : 'Select a device'}
                        onChange={(d) => d && !picked.some((p) => p.id === d.id) && setPicked([...picked, { id: d.id, name: d.name }])}
                    />
                    <p className="mt-1.5 text-xs text-white/40">You can also tick devices on the Devices page and choose Suppress alerts.</p>
                </div>
            )}

            <DurationField minutes={minutes} onChange={setMinutes} />

            <label className="block">
                <span className={label}>Reason (required)</span>
                <input value={reason} maxLength={500} onChange={(e) => setReason(e.target.value)} placeholder="Provider is working on the line" className={`${smallField} w-full placeholder:text-white/30`} />
            </label>

            {defaults && (
                <div>
                    <TypesField title="Alerts to hold" choices={defaults.choices} value={shown} onChange={setTypes} />
                    <p className="mt-1.5 text-xs text-white/40">Starts with your defaults. Everything else is still sent.</p>
                </div>
            )}

            <div className="flex items-center justify-between gap-3 text-sm text-white/70">
                <span>Still alert if a device stays down for {defaults?.outage_minutes ?? 15} minutes</span>
                <Toggle checked={outage} onChange={setOutage} label="Still alert if a device stays down" />
            </div>

            <div className="flex items-center justify-end gap-2">
                <button type="button" onClick={onDone} className={quietBtn}>Cancel</button>
                <button type="submit" disabled={!ready} className={primaryBtn}>
                    {save.isPending ? 'Saving...' : ids.length > 1 ? `Suppress ${ids.length} devices` : 'Suppress device'}
                </button>
            </div>
        </form>
    );
}
