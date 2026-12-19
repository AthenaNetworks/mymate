import { PauseCircle } from '@phosphor-icons/react';
import { usePausedDeviceSettings, useUpdatePausedDeviceSettings, type PausedDeviceSettings } from '../api/pausedDevices';
import { pushToast } from '../../../lib/toast';

const card = 'min-w-0 rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';

const OPTIONS: { key: keyof PausedDeviceSettings; label: string; hint: string }[] = [
    { key: 'geo_map', label: 'Show paused devices on the Geo map', hint: 'Off by default: the Geo page shows only devices being monitored.' },
    { key: 'wallboards', label: 'Show paused devices on wallboards', hint: 'On by default. Applies to shared wallboard links, on their map and geo views.' },
];

/**
 * Where paused devices (polling off) appear, for everyone. Elsewhere in the console they always
 * show, drawn as paused: a struck-through dot, and a dimmed card on maps.
 */
export function PausedDevicesSection() {
    const { data } = usePausedDeviceSettings();
    const update = useUpdatePausedDeviceSettings();

    function toggle(key: keyof PausedDeviceSettings, on: boolean) {
        update.mutate({ [key]: on }, {
            onSuccess: () => pushToast({ title: 'Saved', tone: 'info' }),
            onError: () => pushToast({ title: "Couldn't save", tone: 'down' }),
        });
    }

    return (
        <section className={card}>
            <div className="mb-4 flex items-center gap-2">
                <PauseCircle weight="light" className="h-4 w-4 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Paused devices</h2>
                    <p className="text-xs text-white/40">A paused device isn't pinged or polled, so its status is the last one seen. Everywhere else it shows with a struck-through dot.</p>
                </div>
            </div>
            <div className="space-y-3">
                {OPTIONS.map((o) => (
                    <label key={o.key} className="flex items-start justify-between gap-3 text-sm text-white/70">
                        <span>
                            {o.label}
                            <span className="mt-0.5 block text-[11px] text-white/40">{o.hint}</span>
                        </span>
                        <input
                            type="checkbox"
                            className="mt-1 h-4 w-4 shrink-0 accent-emerald-500"
                            disabled={!data || update.isPending}
                            checked={data?.[o.key] ?? false}
                            onChange={(e) => toggle(o.key, e.target.checked)}
                        />
                    </label>
                ))}
            </div>
        </section>
    );
}
