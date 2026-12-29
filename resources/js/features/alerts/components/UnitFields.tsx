import type { AlertPolicyParams } from '../../../types';

type Kind = 'down' | 'change' | 'standby' | 'link';

const KINDS: { key: Kind; label: string; hint: string; short: string }[] = [
    { key: 'down', label: 'A unit is down or missing', hint: "The device still answers, so Device down doesn't fire for this.", short: 'Unit down' },
    { key: 'change', label: 'The active unit changes', hint: 'Sent once, naming the unit that took over.', short: 'Failover' },
    { key: 'standby', label: "The standby isn't ready", hint: "It's out of sync, or lost a cable or a whole trunk the active unit still has.", short: 'Standby not ready' },
    { key: 'link', label: 'The link between chassis loses ports', hint: 'Critical when none is left.', short: 'Chassis link' },
];

const CLOSE: { value: number; label: string }[] = [
    { value: 15, label: '15 minutes' },
    { value: 60, label: '1 hour' },
    { value: 240, label: '4 hours' },
    { value: 1440, label: '1 day' },
    { value: 10080, label: '7 days' },
    { value: 0, label: 'Never' },
];
const DEFAULT_CLOSE = 60;

const watches = (p: AlertPolicyParams, k: Kind) => p.units?.[k] ?? true;

/** What a device_units policy watches, for the policy list. */
export function unitSummary(p: AlertPolicyParams): string[] {
    return KINDS.filter((k) => watches(p, k.key)).map((k) => k.short);
}

/** device_units: which unit trouble to tell about, and when a failover is over. */
export function UnitFields({ params, onChange }: { params: AlertPolicyParams; onChange: (p: AlertPolicyParams) => void }) {
    const close = params.failover_close_minutes ?? DEFAULT_CLOSE;
    // One set through the API needn't be in the list.
    const options = CLOSE.some((c) => c.value === close) ? CLOSE : [...CLOSE, { value: close, label: `${close} minutes` }];

    return (
        <div className="space-y-2.5">
            <p className="px-1 text-[11px] text-white/35">
                For devices that are several boxes behind one address: a firewall pair, or switch chassis run as one. They have a Units tab on their page.
            </p>
            <p className="text-sm text-white/70">Alert when</p>
            {KINDS.map((k) => (
                <div key={k.key}>
                    <label className="flex items-start justify-between gap-3 text-sm text-white/70">
                        <span>
                            {k.label}
                            <span className="mt-0.5 block text-[11px] text-white/35">{k.hint}</span>
                        </span>
                        <input
                            type="checkbox"
                            className="mt-1 h-4 w-4 shrink-0 accent-emerald-500"
                            checked={watches(params, k.key)}
                            onChange={(e) => onChange({ ...params, units: { ...params.units, [k.key]: e.target.checked } })}
                        />
                    </label>
                    {k.key === 'change' && watches(params, 'change') && (
                        <label className="mt-2 flex items-center justify-between gap-3 pl-4 text-sm text-white/70">
                            <span>
                                Close it once all units are healthy for
                                <span className="mt-0.5 block text-[11px] text-white/35">
                                    {close === 0 ? 'It stays open until the first unit is active again.' : 'It closes by itself, whichever unit is active then.'}
                                </span>
                            </span>
                            <select
                                className="w-36 shrink-0 rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                                value={close}
                                onChange={(e) => onChange({ ...params, failover_close_minutes: Number(e.target.value) })}
                            >
                                {options.map((c) => (
                                    <option key={c.value} value={c.value}>
                                        {c.label}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                </div>
            ))}
            <p className="px-1 text-[11px] text-white/35">Trunk and port alerts caused by the same unit are listed inside this alert, not sent one by one.</p>
        </div>
    );
}
