import { useState } from 'react';
import { Check } from '@phosphor-icons/react';
import { clockTime } from '../../../lib/alertSuppression';
import type { AlertConditionType } from '../../../types';

export const smallField =
    'rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none transition focus:ring-2 focus:ring-emerald-400/60';
export const label = 'mb-1.5 block text-[10px] font-medium uppercase tracking-[0.16em] text-white/40';
export const quietBtn = 'rounded-full px-4 py-2 text-sm font-medium text-white/60 transition-colors hover:text-white/90';
export const primaryBtn =
    'rounded-full bg-emerald-500 px-5 py-2 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40';

export const MAX_MINUTES = 30 * 24 * 60;

const PRESETS = [
    { minutes: 60, label: '1 hour' },
    { minutes: 240, label: '4 hours' },
    { minutes: 1440, label: '1 day' },
    { minutes: 7 * 1440, label: '7 days' },
];

/** Shorter names than the policy editor's: here they're buttons side by side. */
const TYPE_LABELS: Partial<Record<AlertConditionType, string>> = {
    device_down: 'Device down',
    interface_down: 'Port down',
    probe_down: 'Probe down',
    probe_slow: 'Probe slow',
    poll_failed: 'Polling failed',
    high_metric: 'High CPU, memory or temperature',
    optical_power: 'Optical power',
    syslog_match: 'Syslog match',
    backup_failed: 'Backup failed',
    upgrade_failed: 'Upgrade failed',
    connection_health: 'Connection health',
    site_health: 'Site health',
};
export const typeLabel = (t: string) => TYPE_LABELS[t as AlertConditionType] ?? t;

function Pill({ on, onClick, children }: { on: boolean; onClick: () => void; children: string }) {
    return (
        <button
            type="button"
            aria-pressed={on}
            onClick={onClick}
            className={`flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-medium ring-1 transition-colors ${
                on ? 'bg-emerald-500/10 text-emerald-300 ring-emerald-400/25' : 'text-white/50 ring-white/10 hover:text-white/85'
            }`}
        >
            {on && <Check weight="bold" className="h-3 w-3" />}
            {children}
        </button>
    );
}

/** How long to suppress: a preset, or any number of hours or days up to 30 days. 0 = not valid yet. */
export function DurationField({ minutes, onChange }: { minutes: number; onChange: (m: number) => void }) {
    const [custom, setCustom] = useState(false);
    const [amount, setAmount] = useState('12');
    const [unit, setUnit] = useState(60);
    const set = (a: string, u: number) => {
        setAmount(a);
        setUnit(u);
        const m = Math.round(Number(a) * u);
        onChange(Number.isFinite(m) && m >= 5 && m <= MAX_MINUTES ? m : 0);
    };

    return (
        <div>
            <span className={label}>For how long</span>
            <div className="flex flex-wrap items-center gap-1.5">
                {PRESETS.map((p) => (
                    <Pill key={p.minutes} on={!custom && minutes === p.minutes} onClick={() => { setCustom(false); onChange(p.minutes); }}>
                        {p.label}
                    </Pill>
                ))}
                <Pill on={custom} onClick={() => { setCustom(true); set(amount, unit); }}>Custom</Pill>
                {custom && (
                    <>
                        <input
                            type="number"
                            min={1}
                            value={amount}
                            aria-label="Duration"
                            onChange={(e) => set(e.target.value, unit)}
                            className={`${smallField} w-20 text-right tabular-nums`}
                        />
                        <select value={unit} aria-label="Unit" onChange={(e) => set(amount, Number(e.target.value))} className={smallField}>
                            <option value={60}>hours</option>
                            <option value={1440}>days</option>
                        </select>
                    </>
                )}
            </div>
            <p className="mt-1.5 text-xs text-white/40">
                {minutes > 0 ? `Until ${clockTime(new Date(Date.now() + minutes * 60_000))}` : 'Up to 30 days'}
            </p>
        </div>
    );
}

/** The alert types to hold. At least one has to stay on. */
export function TypesField({
    title,
    choices,
    value,
    onChange,
}: {
    title: string;
    choices: AlertConditionType[];
    value: AlertConditionType[];
    onChange: (v: AlertConditionType[]) => void;
}) {
    return (
        <div>
            <span className={label}>{title}</span>
            <div className="flex flex-wrap gap-1.5">
                {choices.map((c) => (
                    <Pill key={c} on={value.includes(c)} onClick={() => onChange(value.includes(c) ? value.filter((v) => v !== c) : [...value, c])}>
                        {typeLabel(c)}
                    </Pill>
                ))}
            </div>
        </div>
    );
}
