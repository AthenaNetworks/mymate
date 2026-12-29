import { useState } from 'react';
import { Bell, ChartLine, Eye, EyeSlash, Plus, PencilSimple, Trash, PaperPlaneTilt, Wrench } from '@phosphor-icons/react';
import { ConfirmDialog } from '../../../components/Dialog';
import { ScopeEditor } from '../../../components/ScopeEditor';
import { ScopeChips } from '../../../components/ScopeChips';
import { InterfaceFilterEditor, interfaceFilterSummary } from './InterfaceFilterEditor';
import { TrunkPreview } from './TrunkPreview';
import { UnitFields, unitSummary } from './UnitFields';
import { SyslogRuleFields, syslogRuleSummary } from './SyslogRuleFields';
import { useAlertPolicies, useSaveAlertPolicy, useDeleteAlertPolicy, type AlertPolicyInput } from '../api/alertPolicies';
import {
    useMaintenanceWindows,
    useSaveMaintenanceWindow,
    useDeleteMaintenanceWindow,
    type MaintenanceWindowInput,
} from '../api/maintenanceWindows';
import { useAlertTransports, useSaveAlertTransport, useDeleteAlertTransport, useTestTransport, type AlertTransportInput } from '../api/alertTransports';
import { useAlertEvents, useAckAlertEvent, useSlowDevices, useTrialAlertEvents } from '../api/alertEvents';
import { openDevicePage } from '../../device-page/lib/location';
import { AlertGraphs, hasAlertGraphs } from './AlertGraphs';
import { useIsAdmin } from '../../auth/api/auth';
import { relativeTime } from '../../../lib/relativeTime';
import { describeScope, hasIncludeRules, isFleetWide } from '../../../lib/scope';
import { useMaps } from '../../maps/api/maps';
import { pushToast } from '../../../lib/toast';
import { validationMessage } from '../../../lib/apiClient';
import type { AlertConditionType, AlertEvent, AlertPolicy, AlertPolicyParams, AlertTransport, MaintenanceWindow, MessageFormat, NetworkMap } from '../../../types';
import { ALERT_CONDITIONS } from '../../../lib/alertConditions';
import { TemplatesView } from './TemplatesView';
import { useAlertTemplates } from '../api/alertTemplates';

// device-scoped conditions; new_discovery is fleet-wide (candidates aren\'t devices yet).
const SCOPED_CONDITIONS: AlertConditionType[] = ['device_down', 'high_util', 'low_throughput', 'interface_down', 'upgrade_failed', 'backup_failed', 'high_metric', 'probe_down', 'probe_slow', 'optical_power', 'poll_failed', 'syslog_match', 'connection_health', 'site_health', 'trunk_ports', 'device_units'];


// Conditions that get the generic "Sustained for" field. device_down has its own wording for
// the same setting; the one-shot events (upgrade/backup failed, new discovery) have nothing to
// sustain - they stay true until something else changes them.
const SUSTAINABLE_CONDITIONS: AlertConditionType[] = ['high_util', 'low_throughput', 'interface_down', 'high_metric', 'optical_power', 'probe_down', 'probe_slow', 'agent_down', 'connection_health', 'site_health', 'trunk_ports', 'device_units'];

// connection_health's thresholds, as the server defaults them (ConnectionHealth::DEFAULTS).
const HEALTH_DEFAULTS = {
    latency_margin_ms: 5,
    latency_margin_pct: 25,
    latency_ratio: 1.3,
    loss_pct: 3,
    loss_critical_pct: 5,
    loss_ratio: 10,
    flap_drops: 3,
    upstream_grace_minutes: 20,
} as const;

type HealthKey = keyof typeof HEALTH_DEFAULTS;

const HEALTH_FIELDS: { key: HealthKey; label: string; hint: string; min: number; max: number; step: string }[] = [
    { key: 'latency_margin_ms', label: 'Latency margin (ms)', hint: 'at least this far over the usual p90', min: 0, max: 1000, step: '1' },
    { key: 'latency_margin_pct', label: 'Latency margin (% of usual)', hint: 'or this share of the usual median, whichever is more', min: 0, max: 1000, step: '1' },
    { key: 'latency_ratio', label: 'Latency ratio', hint: 'and the fastest pings at least this many times their usual', min: 1, max: 20, step: '0.1' },
    { key: 'loss_pct', label: 'Loss (%)', hint: 'lost / sent over the last hour', min: 0.1, max: 100, step: '0.5' },
    { key: 'loss_critical_pct', label: 'Critical loss (%)', hint: 'marked critical from here', min: 0.1, max: 100, step: '0.5' },
    { key: 'loss_ratio', label: 'Loss ratio', hint: 'and at least this many times the usual loss', min: 1, max: 1000, step: '1' },
    { key: 'flap_drops', label: 'Drops for flapping', hint: 'times it went down in 30 min', min: 2, max: 30, step: '1' },
    { key: 'upstream_grace_minutes', label: 'Upstream grace (min)', hint: 'a device with an upstream waits this long, so a sick upstream can take it in', min: 0, max: 120, step: '1' },
];

/** connection_health: how far above each connection's usual figures counts, and what it watches. */
function ConnectionHealthFields({ params, onChange }: { params: AlertPolicyParams; onChange: (p: AlertPolicyParams) => void }) {
    return (
        <>
            <p className="px-1 text-[11px] text-white/35">
                Watches internet devices and devices with a port described "WAN...", against each one's usual figures
                from the nightly baseline: latency over the last 10 min, loss over the last hour, drops in the last 30
                min, and WAN ports that negotiated slower than they were. A device whose upstream (its parent, or the
                internet device it's linked to) is unhealthy too is listed under the upstream's alert instead of
                being sent on its own. Down devices are left to "Device down". Try it as a trial run first.
            </p>
            {HEALTH_FIELDS.map((f) => (
                <label key={f.key} className="flex items-center justify-between gap-3 text-sm text-white/70">
                    <span>
                        {f.label}
                        <span className="mt-0.5 block text-[11px] text-white/35">{f.hint}</span>
                    </span>
                    <input
                        type="number"
                        min={f.min}
                        max={f.max}
                        step={f.step}
                        value={params[f.key] ?? HEALTH_DEFAULTS[f.key]}
                        onChange={(e) => onChange({ ...params, [f.key]: Number(e.target.value) })}
                        className={numberInput}
                    />
                </label>
            ))}
        </>
    );
}

// site_health's settings, as the server defaults them (SiteHealth::DEFAULTS).
const SITE_DEFAULTS = {
    restart_count: 2,
    restart_hours: 24,
    segment_margin_ms: 5,
    segment_margin_pct: 25,
} as const;

type SiteKey = keyof typeof SITE_DEFAULTS;

const SITE_FIELDS: { key: SiteKey; label: string; hint: string; min: number; max: number; step: string }[] = [
    { key: 'restart_count', label: 'Restarts', hint: 'this many restarts or more counts (upgrades left out)', min: 1, max: 50, step: '1' },
    { key: 'restart_hours', label: 'Restarts within (hours)', hint: 'over this many hours', min: 1, max: 168, step: '1' },
    { key: 'segment_margin_ms', label: 'Segment margin (ms)', hint: 'slowed at least this much more than the rest of the site', min: 0, max: 1000, step: '1' },
    { key: 'segment_margin_pct', label: 'Segment margin (% of usual)', hint: 'or this share of its usual median, whichever is more', min: 0, max: 1000, step: '1' },
];

/** site_health: what counts as restarting, and how much slower than the rest of the site is slow. */
function SiteHealthFields({ params, onChange }: { params: AlertPolicyParams; onChange: (p: AlertPolicyParams) => void }) {
    return (
        <>
            <p className="px-1 text-[11px] text-white/35">
                Watches switches, access points, servers and the rest inside each site (routers and internet devices are
                Connection health's): devices that keep restarting, uplinks that negotiated slower than they were, and
                segments where a device and the devices behind it are slower than the rest of the site. A device slow on
                its own goes on the "Slow to answer" list instead. A site is the devices' Site, else everything behind one
                router, else their address block. Try it as a trial run first.
            </p>
            {SITE_FIELDS.map((f) => (
                <label key={f.key} className="flex items-center justify-between gap-3 text-sm text-white/70">
                    <span>
                        {f.label}
                        <span className="mt-0.5 block text-[11px] text-white/35">{f.hint}</span>
                    </span>
                    <input
                        type="number"
                        min={f.min}
                        max={f.max}
                        step={f.step}
                        value={params[f.key] ?? SITE_DEFAULTS[f.key]}
                        onChange={(e) => onChange({ ...params, [f.key]: Number(e.target.value) })}
                        className={numberInput}
                    />
                </label>
            ))}
        </>
    );
}

const numberInput =
    'w-24 rounded-xl bg-white/[0.03] px-3 py-2 text-right text-sm tabular-nums text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60';

/** The breach has to hold this long before it notifies, and clear this long before it resolves. */
function SustainedField({ value, onChange }: { value: number; onChange: (v: number) => void }) {
    return (
        <>
            <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                <span>
                    Sustained for (min)
                    <span className="ml-1 text-[11px] text-white/35">0 = instant</span>
                </span>
                <input type="number" min={0} max={1440} value={value} onChange={(e) => onChange(Number(e.target.value))} className={numberInput} />
            </label>
            <p className="px-1 text-[11px] text-white/35">
                Has to stay true this long before it notifies, and clear this long before it resolves - so something
                that flaps inside the window never sends anything.
            </p>
        </>
    );
}

const field =
    'w-full rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none ' +
    'transition duration-300 ease-fluid focus:bg-white/[0.05] focus:ring-2 focus:ring-emerald-400/60';
const card = 'rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';
const iconBtn = 'rounded-md p-1 text-white/40 transition-colors hover:bg-white/5 hover:text-white/80';


// Threshold means something different per condition (% util, Mbps floor, ms, metric value), so
// a new policy - or a switch of condition - starts from that condition's own sensible default. A
// flat 90 used to leak across, giving a new low-throughput policy a 90 Mbps floor.
const DEFAULT_THRESHOLD: Partial<Record<AlertConditionType, number>> = {
    high_util: 90,
    low_throughput: 1,
    probe_slow: 1000,
    high_metric: 90,
};

/**
 * Whether a scoped policy takes its devices over from a fleet-wide policy for the same condition
 * (GitHub #32), so one outage doesn't notify twice. Automatic does for a scope that picks devices
 * in, and doesn't for one that only has exceptions ("everything except access points"), which
 * would otherwise take nearly the whole fleet from the fleet-wide policy.
 */
function FleetWideOverrideField({
    value,
    scope,
    onChange,
}: {
    value: boolean | null;
    scope: AlertPolicyInput['scope'];
    onChange: (v: boolean | null) => void;
}) {
    const automatic = hasIncludeRules(scope);
    const choice = value === null ? 'auto' : value ? 'take' : 'share';
    return (
        <>
            <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                <span>With a fleet-wide policy</span>
                <select
                    className="w-60 rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                    value={choice}
                    onChange={(e) => onChange(e.target.value === 'auto' ? null : e.target.value === 'take')}
                >
                    <option value="auto">Automatic ({automatic ? 'only this one alerts' : 'both alert'})</option>
                    <option value="take">Only this policy alerts</option>
                    <option value="share">Both policies alert</option>
                </select>
            </label>
            <p className="px-1 text-[11px] text-white/35">
                When a policy for the same condition covers every device, it normally stays quiet about the devices
                this one covers, so a problem isn't sent twice. Automatic does that when Applies to picks devices
                (types, maps or devices), but not when it only has exceptions - "everything except access points"
                would otherwise silence the fleet-wide policy for nearly every device.
            </p>
        </>
    );
}

function PolicyForm({ initial, transports, onDone }: { initial?: AlertPolicy; transports: AlertTransport[]; onDone: () => void }) {
    const save = useSaveAlertPolicy();
    const [form, setForm] = useState<AlertPolicyInput>({
        id: initial?.id,
        name: initial?.name ?? '',
        condition: initial?.condition ?? 'device_down',
        params: {
            // Everything saved first, so a setting this form doesn't list isn't lost on save.
            ...initial?.params,
            threshold: initial?.params?.threshold ?? DEFAULT_THRESHOLD[initial?.condition ?? 'device_down'] ?? 90,
            duration_minutes: initial?.params?.duration_minutes ?? 0,
            suppress_dependent: initial?.params?.suppress_dependent ?? true,
            metric: initial?.params?.metric ?? 'cpu',
            target: initial?.params?.target ?? 'links',
            interfaces: initial?.params?.interfaces ?? { mode: 'all' },
            // syslog_match (FR-42)
            pattern: initial?.params?.pattern,
            match: initial?.params?.match,
            severity: initial?.params?.severity,
            program: initial?.params?.program,
            min_count: initial?.params?.min_count,
            quiet_minutes: initial?.params?.quiet_minutes,
            notify_recovery: initial?.params?.notify_recovery,
        },
        scope: initial?.scope ?? { type: 'all' },
        overrides_fleet_wide: initial?.overrides_fleet_wide ?? null,
        enabled: initial?.enabled ?? true,
        transport_ids: initial?.transport_ids ?? [],
    });
    const set = <K extends keyof AlertPolicyInput>(k: K, v: AlertPolicyInput[K]) => setForm((f) => ({ ...f, [k]: v }));
    const toggleTransport = (id: number) =>
        set('transport_ids', (form.transport_ids ?? []).includes(id) ? (form.transport_ids ?? []).filter((t) => t !== id) : [...(form.transport_ids ?? []), id]);

    function submit() {
        save.mutate(form, {
            onSuccess: () => {
                pushToast({ title: initial ? 'Policy updated' : 'Policy added', tone: 'info' });
                onDone();
            },
            onError: () => pushToast({ title: 'Couldn\'t save policy', tone: 'down' }),
        });
    }

    return (
        <div className="space-y-2.5 rounded-xl bg-white/[0.03] p-3 ring-1 ring-white/10">
            <input className={field} placeholder="Policy name" value={form.name} onChange={(e) => set('name', e.target.value)} />
            <select
                className={field}
                value={form.condition}
                onChange={(e) => {
                    const condition = e.target.value as AlertConditionType;
                    // A new connection or site health policy starts as a trial, held like the backtests (20 / 30 min).
                    const health =
                        initial ? {}
                        : condition === 'connection_health' ? { shadow: true, duration_minutes: 20 }
                        : condition === 'site_health' ? { shadow: true, duration_minutes: 30 }
                        : condition === 'trunk_ports' ? { duration_minutes: 2 }
                        : condition === 'device_units' ? { duration_minutes: 1 }
                        : {};
                    // Trunks aren't picked one by one.
                    if (condition === 'trunk_ports' && form.params?.interfaces?.mode === 'selected') Object.assign(health, { interfaces: { mode: 'all' } });
                    setForm((f) => ({ ...f, condition, params: { ...f.params, threshold: DEFAULT_THRESHOLD[condition] ?? f.params?.threshold, ...health } }));
                }}
            >
                {ALERT_CONDITIONS.map((c) => (
                    <option key={c.value} value={c.value}>
                        {c.label}
                    </option>
                ))}
            </select>
            {SCOPED_CONDITIONS.includes(form.condition) && (
                <ScopeEditor scope={form.scope ?? { type: 'all' }} onChange={(s) => set('scope', s)} />
            )}
            {SCOPED_CONDITIONS.includes(form.condition) && form.condition !== 'syslog_match' && !isFleetWide(form.scope) && (
                <FleetWideOverrideField
                    value={form.overrides_fleet_wide ?? null}
                    scope={form.scope}
                    onChange={(v) => set('overrides_fleet_wide', v)}
                />
            )}
            {form.condition === 'syslog_match' && (
                <SyslogRuleFields params={form.params ?? {}} onChange={(params) => set('params', params)} />
            )}
            {form.condition === 'device_down' && (
                <>
                    <label className="flex items-start justify-between gap-3 text-sm text-white/70">
                        <span>
                            Suppress dependents
                            <span className="mt-0.5 block text-[11px] text-white/35">
                                Don't alert on devices behind a down parent - only the root-cause device fires.
                            </span>
                        </span>
                        <input
                            type="checkbox"
                            className="mt-1 h-4 w-4 shrink-0 accent-emerald-500"
                            checked={form.params?.suppress_dependent ?? true}
                            onChange={(e) => set('params', { ...form.params, suppress_dependent: e.target.checked })}
                        />
                    </label>
                    <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                        <span>
                            Down for (min) before notifying
                            <span className="ml-1 text-[11px] text-white/35">0 = notify immediately</span>
                        </span>
                        <input
                            type="number"
                            min={0}
                            max={1440}
                            value={form.params?.duration_minutes ?? 0}
                            onChange={(e) => set('params', { ...form.params, duration_minutes: Number(e.target.value) })}
                            className="w-24 rounded-xl bg-white/[0.03] px-3 py-2 text-right text-sm tabular-nums text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                        />
                    </label>
                    <p className="px-1 text-[11px] text-white/35">
                        A device that recovers before this window elapses never notifies (no down + recovery spam for
                        brief flaps). The Dashboard and map always show live status regardless of this setting.
                    </p>
                </>
            )}
            {form.condition === 'high_util' && (
                <>
                    <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                        <span>Utilisation threshold (%)</span>
                        <input
                            type="number"
                            min={1}
                            max={100}
                            value={form.params?.threshold ?? 90}
                            onChange={(e) => set('params', { ...form.params, threshold: Number(e.target.value) })}
                            className="w-24 rounded-xl bg-white/[0.03] px-3 py-2 text-right text-sm tabular-nums text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                        />
                    </label>
                    <p className="px-1 text-[11px] text-white/35">
                        Evaluated per link, against its effective speed (override or slowest end).
                    </p>
                </>
            )}
            {form.condition === 'low_throughput' && (
                <>
                    <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                        <span>Watch</span>
                        <select
                            className="w-52 rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                            value={form.params?.target ?? 'links'}
                            onChange={(e) => {
                                const target = e.target.value as 'links' | 'interfaces';
                                // Every port isn't allowed here, so start from a pattern instead.
                                const interfaces =
                                    target === 'interfaces' && (form.params?.interfaces?.mode ?? 'all') === 'all'
                                        ? { mode: 'match' as const, match: 'vlan*' }
                                        : form.params?.interfaces;
                                set('params', { ...form.params, target, interfaces });
                            }}
                        >
                            <option value="links">Links</option>
                            <option value="interfaces">Interfaces (eg a VLAN)</option>
                        </select>
                    </label>
                    {form.params?.target === 'interfaces' && (
                        <InterfaceFilterEditor
                            value={form.params?.interfaces ?? { mode: 'match' }}
                            scope={form.scope ?? { type: 'all' }}
                            allowAll={false}
                            onChange={(interfaces) => set('params', { ...form.params, interfaces })}
                        />
                    )}
                    <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                        <span>Throughput floor (Mbps)</span>
                        <input
                            type="number"
                            min={0}
                            step="any"
                            value={form.params?.threshold ?? 1}
                            onChange={(e) => set('params', { ...form.params, threshold: Number(e.target.value) })}
                            className="w-24 rounded-xl bg-white/[0.03] px-3 py-2 text-right text-sm tabular-nums text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                        />
                    </label>
                    <p className="px-1 text-[11px] text-white/35">
                        {form.params?.target === 'interfaces'
                            ? "Fires when an interface's busiest direction (in or out) drops below this floor while its device is up - eg a VLAN that should always carry traffic, even one that isn't on a link."
                            : "Fires when a link's busiest direction drops below this floor while both ends are up - for a circuit that should always carry traffic. Scope it to those links."}
                    </p>
                </>
            )}
            {form.condition === 'probe_slow' && (
                <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                    <span>Response time threshold (ms)</span>
                    <input
                        type="number"
                        min={1}
                        value={form.params?.threshold ?? 1000}
                        onChange={(e) => set('params', { ...form.params, threshold: Number(e.target.value) })}
                        className="w-24 rounded-xl bg-white/[0.03] px-3 py-2 text-right text-sm tabular-nums text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                    />
                </label>
            )}

            {form.condition === 'interface_down' && (
                <>
                    <InterfaceFilterEditor
                        value={form.params?.interfaces ?? { mode: 'all' }}
                        scope={form.scope ?? { type: 'all' }}
                        onChange={(interfaces) => set('params', { ...form.params, interfaces })}
                    />
                    <p className="px-1 text-[11px] text-white/35">
                        Fires per port when an interface goes operationally down while its device stays up (eg a customer port drops but the uplink is fine). Scope it to the devices you care about, and narrow the ports above if you only want some of them.
                    </p>
                </>
            )}
            {form.condition === 'trunk_ports' && (
                <>
                    <InterfaceFilterEditor
                        trunks
                        value={form.params?.interfaces ?? { mode: 'all' }}
                        scope={form.scope ?? { type: 'all' }}
                        onChange={(interfaces) => set('params', { ...form.params, interfaces })}
                    />
                    <p className="px-1 text-[11px] text-white/35">
                        One alert per trunk when fewer ports are up than expected, naming both ends. With no ports left it's sent again as critical.
                        Trunks not in use never fire.
                    </p>
                    <TrunkPreview scope={form.scope ?? { type: 'all' }} interfaces={form.params?.interfaces ?? { mode: 'all' }} />
                </>
            )}
            {form.condition === 'device_units' && <UnitFields params={form.params ?? {}} onChange={(params) => set('params', params)} />}
            {form.condition === 'high_metric' && (
                <>
                    <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                        <span>Metric</span>
                        <select
                            className="w-44 rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                            value={form.params?.metric ?? 'cpu'}
                            onChange={(e) =>
                                set('params', { ...form.params, metric: e.target.value as 'cpu' | 'mem' | 'temp' | 'latency' | 'loss' })
                            }
                        >
                            <option value="cpu">CPU load</option>
                            <option value="mem">Memory used</option>
                            <option value="temp">Temperature</option>
                            <option value="latency">Latency (ping)</option>
                            <option value="loss">Packet loss</option>
                        </select>
                    </label>
                    <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                        <span>
                            Threshold ({form.params?.metric === 'temp' ? '°C' : form.params?.metric === 'latency' ? 'ms' : '%'})
                        </span>
                        <input
                            type="number"
                            min={1}
                            max={form.params?.metric === 'latency' ? 10000 : form.params?.metric === 'temp' ? 200 : 100}
                            value={form.params?.threshold ?? 90}
                            onChange={(e) => set('params', { ...form.params, threshold: Number(e.target.value) })}
                            className="w-24 rounded-xl bg-white/[0.03] px-3 py-2 text-right text-sm tabular-nums text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                        />
                    </label>
                    <p className="px-1 text-[11px] text-white/35">
                        Uses each device's latest reading (CPU / memory / temperature from the metrics poll, latency
                        and loss from the ping sweep). Stale readings are ignored - a down device alerts via "Device
                        down" instead.
                    </p>
                </>
            )}
            {form.condition === 'connection_health' && (
                <ConnectionHealthFields params={form.params ?? {}} onChange={(params) => set('params', params)} />
            )}
            {form.condition === 'site_health' && <SiteHealthFields params={form.params ?? {}} onChange={(params) => set('params', params)} />}
            {SUSTAINABLE_CONDITIONS.includes(form.condition) && (
                <SustainedField
                    value={form.params?.duration_minutes ?? 0}
                    onChange={(duration_minutes) => set('params', { ...form.params, duration_minutes })}
                />
            )}
            {form.condition === 'optical_power' && (
                <>
                    <div className="flex items-center justify-between gap-2 text-sm text-white/70">
                        <span>Fire when</span>
                        <div className="flex items-center gap-1.5">
                            <select
                                className="rounded-xl bg-white/[0.03] px-2 py-2 text-sm text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                                value={form.params?.optical ?? 'rx'}
                                onChange={(e) => set('params', { ...form.params, optical: e.target.value as 'rx' | 'tx' })}
                            >
                                <option value="rx">Rx power</option>
                                <option value="tx">Tx power</option>
                            </select>
                            <select
                                className="rounded-xl bg-white/[0.03] px-2 py-2 text-sm text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                                value={form.params?.bound ?? 'below'}
                                onChange={(e) => set('params', { ...form.params, bound: e.target.value as 'below' | 'above' })}
                            >
                                <option value="below">is below</option>
                                <option value="above">is above</option>
                            </select>
                        </div>
                    </div>
                    <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                        <span>Threshold (dBm)</span>
                        <input
                            type="number"
                            min={-60}
                            max={30}
                            step="0.1"
                            value={form.params?.dbm ?? -25}
                            onChange={(e) => set('params', { ...form.params, dbm: Number(e.target.value) })}
                            className="w-24 rounded-xl bg-white/[0.03] px-3 py-2 text-right text-sm tabular-nums text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                        />
                    </label>
                    <p className="px-1 text-[11px] text-white/35">
                        Fires per SFP port. Rx below around -25 dBm usually means a dirty or failing fibre, Rx above
                        about -3 dBm can overload the receiver. Read from MikroTik over the RouterOS API or SNMP on the
                        metrics poll; ports with no module never fire.
                    </p>
                </>
            )}
            {form.condition === 'agent_down' && (
                <p className="px-1 text-[11px] text-white/35">
                    Fires when a remote agent stops heart-beating, and resolves when it reconnects. One alert per
                    agent, fleet-wide. While an agent is offline the devices it polls are rolled up into this alert
                    rather than each raising its own "device down" (turn off "Suppress dependents" on the Device down
                    policy to change that).
                </p>
            )}
            {form.condition === 'poll_failed' && (
                <p className="px-1 text-[11px] text-white/35">
                    Fires when a device still answers ping but its SNMP or RouterOS API polling has stopped
                    working for 10 minutes, for example after a credential change, and resolves when a poll
                    works again. One alert per device.
                </p>
            )}
            {form.condition === 'backup_failed' && (
                <p className="px-1 text-[11px] text-white/35">
                    Fires when a device's most recent config backup failed, and resolves when its next backup
                    succeeds. One alert per device - a device that keeps failing won't re-notify each run.
                </p>
            )}
            <label className="flex items-start gap-2 px-1 text-sm text-white/70">
                <input
                    type="checkbox"
                    className="mt-1"
                    checked={form.params?.shadow ?? false}
                    onChange={(e) => set('params', { ...form.params, shadow: e.target.checked })}
                />
                <span>
                    Trial run
                    <span className="mt-0.5 block text-[11px] text-white/35">
                        Records what it would have sent, but sends nothing and stays out of the alert list.
                    </span>
                </span>
            </label>
            <div>
                <p className="mb-1 px-1 text-[11px] font-medium text-white/45">Deliver via</p>
                <div className="flex flex-wrap gap-1.5">
                    {transports.length === 0 && <span className="px-1 text-xs text-white/35">No transports yet - add one below.</span>}
                    {transports.map((t) => {
                        const on = (form.transport_ids ?? []).includes(t.id);
                        return (
                            <button
                                key={t.id}
                                type="button"
                                onClick={() => toggleTransport(t.id)}
                                className={`rounded-full px-3 py-1 text-xs ring-1 transition ${on ? 'bg-emerald-500/15 text-emerald-200 ring-emerald-400/30' : 'text-white/55 ring-white/10 hover:text-white/85'}`}
                            >
                                {t.name}
                            </button>
                        );
                    })}
                </div>
            </div>
            <label className="flex items-center gap-2 px-1 text-sm text-white/70">
                <input type="checkbox" checked={form.enabled ?? true} onChange={(e) => set('enabled', e.target.checked)} /> Enabled
            </label>
            <div className="flex items-center justify-end gap-2 pt-1">
                <button onClick={onDone} className="rounded-full px-3 py-1.5 text-sm text-white/55 hover:text-white/90">
                    Cancel
                </button>
                <button
                    onClick={submit}
                    disabled={save.isPending || form.name === '' || (form.condition === 'syslog_match' && !form.params?.pattern?.trim())}
                    className="rounded-full bg-emerald-500 px-4 py-1.5 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {save.isPending ? 'Saving...' : 'Save'}
                </button>
            </div>
        </div>
    );
}

/** The message formats of the transport types that have them; `null` is the simple message. */
const FORMATS: Partial<Record<AlertTransport['type'], { value: MessageFormat | null; label: string; hint: string }[]>> = {
    email: [
        { value: 'rich', label: 'Rich (HTML)', hint: 'An HTML email with the details, links and dependents, plus a plain-text copy.' },
        { value: 'plain', label: 'Plain text', hint: 'The template as plain text, with links written out.' },
        { value: 'short', label: 'Short (SMS)', hint: 'One short line, for email-to-SMS gateways and pagers. Many gateways put the subject in front of the text.' },
        { value: null, label: 'One line (original)', hint: 'The original one-line message with the subject "My Mate alert".' },
    ],
    teams: [
        { value: 'card', label: 'Detail card', hint: 'The whole template as a card, with its graphs and buttons.' },
        { value: 'summary', label: 'Summary card', hint: 'The template\'s subject, when and where, and buttons to the device and the alerts.' },
        { value: null, label: 'Simple message', hint: 'The built-in subject, and the alert\'s message where that says more. No template.' },
    ],
    discord: [
        { value: 'card', label: 'Detail card', hint: 'The whole template, with full-size graphs and buttons.' },
        { value: 'summary', label: 'Summary card', hint: 'The template\'s subject, when and where, and buttons to the device and the alerts.' },
        { value: null, label: 'Simple message', hint: 'The built-in subject, and the alert\'s message where that says more. No template.' },
    ],
};

const FORMAT_NAME: Record<MessageFormat, string> = { rich: 'rich', plain: 'plain', short: 'short', card: 'detail card', summary: 'summary card' };

function TransportForm({ initial, onDone }: { initial?: AlertTransport; onDone: () => void }) {
    const save = useSaveAlertTransport();
    const [form, setForm] = useState<AlertTransportInput>({
        id: initial?.id,
        name: initial?.name ?? '',
        type: initial?.type ?? 'slack',
        enabled: initial?.enabled ?? true,
        // A new transport starts with its type's fullest format (see setType); an existing one keeps
        // what it has (null = the simple message).
        format: initial?.format ?? null,
        alert_template_id: initial?.alert_template_id ?? null,
        message_options: initial?.message_options ?? null,
    });
    const set = <K extends keyof AlertTransportInput>(k: K, v: AlertTransportInput[K]) => setForm((f) => ({ ...f, [k]: v }));
    const setOption = (k: 'short_max_length' | 'empty_subject' | 'mention', v: number | string | boolean | null) =>
        setForm((f) => ({ ...f, message_options: { ...(f.message_options ?? {}), [k]: v } }));
    /** Each type has its own formats: go to the new one's first, or back to what was saved. */
    const setType = (type: AlertTransportInput['type']) =>
        setForm((f) => ({ ...f, type, format: type === initial?.type ? initial.format : (FORMATS[type]?.[0].value ?? null) }));
    const formats = FORMATS[form.type];
    const mention = form.message_options?.mention ?? null;
    const [mentionRole, setMentionRole] = useState(mention !== null && mention !== 'here');
    const keepHint = initial ? ' (leave blank to keep)' : '';
    const { data: templates } = useAlertTemplates();

    function submit() {
        save.mutate(form, {
            onSuccess: () => {
                pushToast({ title: initial ? 'Transport updated' : 'Transport added', tone: 'info' });
                onDone();
            },
            onError: (e: unknown) => pushToast({ title: 'Couldn\'t save transport', detail: validationMessage(e), tone: 'down' }),
        });
    }

    return (
        <div className="space-y-2.5 rounded-xl bg-white/[0.03] p-3 ring-1 ring-white/10">
            <input className={field} placeholder="Transport name" value={form.name} onChange={(e) => set('name', e.target.value)} />
            <select className={field} value={form.type} onChange={(e) => setType(e.target.value as AlertTransportInput['type'])}>
                <option value="slack">Slack</option>
                <option value="teams">Microsoft Teams</option>
                <option value="messenger">Messenger</option>
                <option value="discord">Discord</option>
                <option value="telegram">Telegram</option>
                <option value="pagerduty">PagerDuty</option>
                <option value="nocgenie">NOCgenie</option>
                <option value="webhook">Generic webhook</option>
                <option value="email">Email</option>
            </select>
            {form.type === 'email' && (
                <input className={field} placeholder={`Email address${keepHint}`} value={form.email ?? ''} onChange={(e) => set('email', e.target.value)} />
            )}
            {(form.type === 'slack' || form.type === 'teams' || form.type === 'messenger' || form.type === 'discord' || form.type === 'webhook') && (
                <input className={field} placeholder={`Incoming webhook URL${keepHint}`} value={form.webhook_url ?? ''} onChange={(e) => set('webhook_url', e.target.value)} />
            )}
            {formats && (
                <>
                    <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                        <span>Format</span>
                        <select
                            className="w-60 rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                            value={form.format ?? 'legacy'}
                            onChange={(e) => set('format', e.target.value === 'legacy' ? null : (e.target.value as AlertTransportInput['format']))}
                        >
                            {formats.map((f) => (
                                <option key={f.value ?? 'legacy'} value={f.value ?? 'legacy'}>
                                    {f.label}
                                </option>
                            ))}
                        </select>
                    </label>
                    {form.format && (
                        <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                            <span>Template</span>
                            <select
                                className="w-60 rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                                value={form.alert_template_id ?? ''}
                                onChange={(e) => set('alert_template_id', e.target.value === '' ? null : Number(e.target.value))}
                            >
                                <option value="">{templates?.builtin.name ?? 'Built-in default'}</option>
                                {templates?.data.map((t) => (
                                    <option key={t.id} value={t.id}>
                                        {t.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                    {form.format === 'short' && (
                        <>
                            <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                                <span>Cut to (characters)</span>
                                <input
                                    type="number"
                                    min={40}
                                    max={1000}
                                    placeholder="160"
                                    value={form.message_options?.short_max_length ?? ''}
                                    onChange={(e) => setOption('short_max_length', e.target.value === '' ? null : Number(e.target.value))}
                                    className={numberInput}
                                />
                            </label>
                            <label className="flex items-center gap-2 px-1 text-sm text-white/70">
                                <input
                                    type="checkbox"
                                    checked={form.message_options?.empty_subject ?? false}
                                    onChange={(e) => setOption('empty_subject', e.target.checked)}
                                />{' '}
                                Leave the subject empty
                            </label>
                        </>
                    )}
                    {form.type === 'discord' && (
                        <>
                            <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                                <span>Mention</span>
                                <select
                                    className="w-60 rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60"
                                    value={mentionRole ? 'role' : (mention ?? '')}
                                    onChange={(e) => {
                                        setMentionRole(e.target.value === 'role');
                                        setOption('mention', e.target.value === 'here' ? 'here' : null);
                                    }}
                                >
                                    <option value="">Nobody</option>
                                    <option value="here">@here</option>
                                    <option value="role">A role</option>
                                </select>
                            </label>
                            {mentionRole && (
                                <input
                                    className={field}
                                    inputMode="numeric"
                                    placeholder="Role ID (numbers)"
                                    aria-label="Role ID"
                                    value={mention ?? ''}
                                    onChange={(e) => setOption('mention', e.target.value.trim() || null)}
                                />
                            )}
                            {(mentionRole || mention) && (
                                <p className="px-1 text-[11px] text-white/35">
                                    Pinged for new alerts and by Test, not for recoveries.
                                    {mentionRole && ' For the ID, turn on Developer Mode in Discord (User Settings), then right-click the role under Server Settings, Roles.'}
                                </p>
                            )}
                        </>
                    )}
                    <p className="px-1 text-[11px] text-white/35">
                        {formats.find((f) => f.value === (form.format ?? null))?.hint} Templates are on the Templates tab.
                    </p>
                </>
            )}
            {form.type === 'telegram' && (
                <>
                    <input className={field} placeholder={`Bot token${keepHint}`} value={form.telegram_token ?? ''} onChange={(e) => set('telegram_token', e.target.value)} />
                    <input className={field} placeholder={`Chat ID${keepHint}`} value={form.telegram_chat_id ?? ''} onChange={(e) => set('telegram_chat_id', e.target.value)} />
                </>
            )}
            {form.type === 'pagerduty' && (
                <input className={field} placeholder={`Integration routing key${keepHint}`} value={form.pagerduty_key ?? ''} onChange={(e) => set('pagerduty_key', e.target.value)} />
            )}
            {/* Token from NOCgenie's Integrations > Add integration > My Mate. The URL is only for a self-hosted NOCgenie. */}
            {form.type === 'nocgenie' && (
                <>
                    <input className={field} placeholder={`Integration token${keepHint}`} value={form.nocgenie_token ?? ''} onChange={(e) => set('nocgenie_token', e.target.value)} />
                    <input className={field} placeholder={`Self-hosted URL (blank for app.nocgenie.com)${keepHint}`} value={form.nocgenie_url ?? ''} onChange={(e) => set('nocgenie_url', e.target.value)} />
                </>
            )}
            <label className="flex items-center gap-2 px-1 text-sm text-white/70">
                <input type="checkbox" checked={form.enabled ?? true} onChange={(e) => set('enabled', e.target.checked)} /> Enabled
            </label>
            <div className="flex items-center justify-end gap-2 pt-1">
                <button onClick={onDone} className="rounded-full px-3 py-1.5 text-sm text-white/55 hover:text-white/90">
                    Cancel
                </button>
                <button
                    onClick={submit}
                    disabled={save.isPending || form.name === ''}
                    className="rounded-full bg-emerald-500 px-4 py-1.5 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {save.isPending ? 'Saving...' : 'Save'}
                </button>
            </div>
        </div>
    );
}

// ISO <-> the `datetime-local` input value (which is naive local time).
function toLocalInput(iso: string | null): string {
    if (!iso) return '';
    const d = new Date(iso);
    return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
}
const fromLocalInput = (v: string): string => new Date(v).toISOString();

function MaintenanceForm({ initial, onDone }: { initial?: MaintenanceWindow; onDone: () => void }) {
    const save = useSaveMaintenanceWindow();
    const [form, setForm] = useState<MaintenanceWindowInput>({
        id: initial?.id,
        name: initial?.name ?? '',
        starts_at: toLocalInput(initial?.starts_at ?? null) || toLocalInput(new Date().toISOString()),
        ends_at: toLocalInput(initial?.ends_at ?? null) || toLocalInput(new Date(Date.now() + 2 * 3600_000).toISOString()),
        scope: initial?.scope ?? { type: 'all' },
        enabled: initial?.enabled ?? true,
    });
    const set = <K extends keyof MaintenanceWindowInput>(k: K, v: MaintenanceWindowInput[K]) => setForm((f) => ({ ...f, [k]: v }));

    function submit() {
        save.mutate(
            { ...form, starts_at: fromLocalInput(form.starts_at), ends_at: fromLocalInput(form.ends_at) },
            {
                onSuccess: () => {
                    pushToast({ title: initial ? 'Window updated' : 'Window added', tone: 'info' });
                    onDone();
                },
                onError: () => pushToast({ title: 'Couldn\'t save the window', detail: 'Check the dates (end must be after start).', tone: 'down' }),
            },
        );
    }

    return (
        <div className="space-y-2.5 rounded-xl bg-white/[0.03] p-3 ring-1 ring-white/10">
            <input className={field} placeholder="What's happening (e.g. Core router upgrade)" value={form.name} onChange={(e) => set('name', e.target.value)} />
            <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                <span>Start</span>
                <input type="datetime-local" className="w-56 rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60" value={form.starts_at} onChange={(e) => set('starts_at', e.target.value)} />
            </label>
            <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                <span>End</span>
                <input type="datetime-local" className="w-56 rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60" value={form.ends_at} onChange={(e) => set('ends_at', e.target.value)} />
            </label>
            <ScopeEditor scope={form.scope ?? { type: 'all' }} onChange={(s) => set('scope', s)} />
            <label className="flex items-center gap-2 px-1 text-sm text-white/70">
                <input type="checkbox" checked={form.enabled ?? true} onChange={(e) => set('enabled', e.target.checked)} /> Enabled
            </label>
            <p className="px-1 text-[11px] text-white/35">
                While active, alerts are held for the devices in scope - a device that goes down (or breaches a
                threshold) during the window won't notify, and won't send a false recovery when the window ends.
            </p>
            <div className="flex items-center justify-end gap-2 pt-1">
                <button onClick={onDone} className="rounded-full px-3 py-1.5 text-sm text-white/55 hover:text-white/90">Cancel</button>
                <button
                    onClick={submit}
                    disabled={save.isPending || form.name === ''}
                    className="rounded-full bg-emerald-500 px-4 py-1.5 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {save.isPending ? 'Saving...' : 'Save'}
                </button>
            </div>
        </div>
    );
}

const METRIC_LABEL: Record<string, string> = { cpu: 'CPU', mem: 'Memory', temp: 'Temperature', latency: 'Latency', loss: 'Packet loss' };

/** What makes a policy fire, in a few words each: "Over 90%", "For 10 min", "Suppresses dependents". */
function policyTriggers(p: AlertPolicy): string[] {
    const t = p.params ?? {};
    const minutes = t.duration_minutes ?? 0;
    const out: string[] = [];
    switch (p.condition) {
        case 'device_down':
            out.push(minutes > 0 ? `After ${minutes} min down` : 'Notifies at once');
            out.push((t.suppress_dependent ?? true) ? 'Suppresses dependents' : 'Alerts dependents too');
            return out;
        case 'high_util':
            out.push(`Over ${t.threshold ?? 90}%`);
            break;
        case 'low_throughput':
            out.push(`Under ${t.threshold ?? 1} Mbps on ${t.target === 'interfaces' ? 'ports' : 'links'}`);
            break;
        case 'high_metric': {
            const unit = t.metric === 'temp' ? '°C' : t.metric === 'latency' ? ' ms' : '%';
            out.push(`${METRIC_LABEL[t.metric ?? 'cpu'] ?? t.metric} over ${t.threshold ?? 90}${unit}`);
            break;
        }
        case 'optical_power':
            out.push(`${(t.optical ?? 'rx') === 'rx' ? 'Rx' : 'Tx'} ${t.bound ?? 'below'} ${t.dbm ?? -25} dBm`);
            break;
        case 'probe_slow':
            out.push(`Slower than ${t.threshold ?? 1000} ms`);
            break;
        case 'syslog_match':
            return syslogRuleSummary(t);
        case 'connection_health':
            out.push(`Loss from ${t.loss_pct ?? HEALTH_DEFAULTS.loss_pct}%`);
            out.push(`${t.flap_drops ?? HEALTH_DEFAULTS.flap_drops} drops = flapping`);
            break;
        case 'device_units':
            out.push(...unitSummary(t));
            break;
        case 'site_health':
            out.push(`${t.restart_count ?? SITE_DEFAULTS.restart_count} restarts in ${t.restart_hours ?? SITE_DEFAULTS.restart_hours} h`);
            out.push(`Segments ${t.segment_margin_ms ?? SITE_DEFAULTS.segment_margin_ms} ms slower than the site`);
            break;
    }
    if (p.condition === 'interface_down' || p.condition === 'trunk_ports' || (p.condition === 'low_throughput' && t.target === 'interfaces')) {
        const ports = interfaceFilterSummary(t.interfaces);
        if (ports) out.push(ports.charAt(0).toUpperCase() + ports.slice(1));
    }
    if (SUSTAINABLE_CONDITIONS.includes(p.condition) && minutes > 0) out.push(`For ${minutes} min`);
    if (t.shadow) out.push('Trial run: sends nothing');
    return out;
}

const DETAILS_KEY = 'mymate.alerts.policy-details';

/** The policy list's Details on/off, remembered in this browser (a display preference only). */
function usePolicyDetails(): [boolean, () => void] {
    const [on, setOn] = useState(() => {
        try {
            return window.localStorage.getItem(DETAILS_KEY) !== 'off';
        } catch {
            return true;
        }
    });
    const toggle = () =>
        setOn((v) => {
            try {
                window.localStorage.setItem(DETAILS_KEY, v ? 'off' : 'on');
            } catch {
                // Storage off: the choice lasts until the page is reloaded.
            }
            return !v;
        });
    return [on, toggle];
}

const badge = 'shrink-0 rounded-full px-2 text-[11px] font-semibold leading-5';

/**
 * One policy in the list. The first line is always there: name, condition and badges (firing,
 * a warning, disabled). With details on it adds what it applies to, what makes it fire, how many
 * devices it covers right now and where it sends.
 */
function PolicyRow({
    policy: p,
    details,
    maps,
    transports,
    firing,
    isAdmin,
    onEdit,
    onDelete,
}: {
    policy: AlertPolicy;
    details: boolean;
    maps: NetworkMap[] | undefined;
    transports: AlertTransport[] | undefined;
    firing: number;
    isAdmin: boolean;
    onEdit: () => void;
    onDelete: () => void;
}) {
    const scoped = SCOPED_CONDITIONS.includes(p.condition);
    const sendsTo = transports?.filter((t) => t.enabled && p.transport_ids?.includes(t.id)) ?? [];
    const nowhere = transports !== undefined && sendsTo.length === 0;
    const matchesNone = scoped && p.coverage?.matched === 0;
    const warning = !p.enabled ? null : matchesNone ? 'Matches no devices' : nowhere ? 'Nowhere to send' : null;
    const sample = p.coverage?.sample ?? [];
    const sampleTitle =
        sample.length > 0 ? `e.g. ${sample.join(', ')}${(p.coverage?.matched ?? 0) > sample.length ? ', ...' : ''}` : undefined;
    const triggers = policyTriggers(p);

    return (
        <div className={`rounded-xl bg-white/[0.02] px-3 py-2 text-sm ring-1 ring-white/[0.06] ${p.enabled ? '' : 'opacity-60'}`}>
            <div className="flex items-center gap-2">
                <span className={`h-1.5 w-1.5 shrink-0 rounded-full ${p.enabled ? 'bg-emerald-400' : 'bg-white/20'}`} />
                <span className="flex min-w-0 flex-1 flex-wrap items-baseline gap-x-1.5">
                    <span className="min-w-0 break-words font-semibold text-white/85">{p.name}</span>
                    <span className="text-white/40">{p.condition_label}</span>
                </span>
                {!p.enabled && <span className={`${badge} bg-white/5 text-white/40`}>Disabled</span>}
                {firing > 0 && <span className={`${badge} bg-rose-500/10 text-rose-300 ring-1 ring-rose-400/25`}>{firing} firing</span>}
                {warning && <span className={`${badge} bg-amber-500/10 text-amber-300 ring-1 ring-amber-400/25`}>{warning}</span>}
                {isAdmin && (
                    <span className="flex shrink-0 items-center">
                        <button onClick={onEdit} className={iconBtn} aria-label={`Edit ${p.name}`}>
                            <PencilSimple weight="bold" className="h-3.5 w-3.5" />
                        </button>
                        <button onClick={onDelete} className={`${iconBtn} hover:bg-rose-500/10 hover:text-rose-300`} aria-label={`Delete ${p.name}`}>
                            <Trash weight="bold" className="h-3.5 w-3.5" />
                        </button>
                    </span>
                )}
            </div>
            {details && (
                <div className="mt-1.5 space-y-1.5 pl-3.5">
                    {scoped ? (
                        <ScopeChips scope={p.scope} maps={maps} deviceNames={p.coverage?.device_names} />
                    ) : (
                        <p className="text-xs text-white/45">
                            {p.condition === 'agent_down' ? 'Applies to every remote agent' : 'Applies to newly discovered devices'}
                        </p>
                    )}
                    <div className="flex flex-wrap gap-x-3.5 gap-y-0.5 text-xs text-white/40">
                        {scoped && p.coverage && (
                            <span className={matchesNone ? 'text-amber-300' : ''}>
                                <span className={`tabular-nums ${sampleTitle ? 'cursor-help underline decoration-white/25 decoration-dotted underline-offset-2' : ''}`} title={sampleTitle}>
                                    Matches <span className="font-medium text-white/60">{p.coverage.matched}</span> of {p.coverage.total} devices
                                </span>
                            </span>
                        )}
                        {triggers.map((t) => (
                            <span key={t}>{t}</span>
                        ))}
                        {scoped && p.overrides_fleet_wide !== null && !isFleetWide(p.scope) && (
                            <span>{p.overrides_fleet_wide ? 'Takes over from fleet-wide policies' : 'Alerts alongside fleet-wide policies'}</span>
                        )}
                        {transports !== undefined &&
                            (nowhere ? (
                                <span className="text-amber-300">No enabled transports</span>
                            ) : (
                                <span>
                                    Sends to <span className="font-medium text-white/60">{sendsTo.map((t) => t.name).join(', ')}</span>
                                </span>
                            ))}
                    </div>
                </div>
            )}
        </div>
    );
}

function MaintenanceSection({ isAdmin }: { isAdmin: boolean }) {
    const { data: windows } = useMaintenanceWindows();
    const { data: maps } = useMaps(); // map names for the scope summaries
    const del = useDeleteMaintenanceWindow();
    const [adding, setAdding] = useState(false);
    const [editing, setEditing] = useState<number | null>(null);

    const fmtRange = (w: MaintenanceWindow) => {
        const s = w.starts_at ? new Date(w.starts_at) : null;
        const e = w.ends_at ? new Date(w.ends_at) : null;
        const opt: Intl.DateTimeFormatOptions = { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' };
        return `${s ? s.toLocaleString(undefined, opt) : '?'} - ${e ? e.toLocaleString(undefined, opt) : '?'}`;
    };

    return (
        <section className={card}>
            <div className="mb-3 flex items-center justify-between">
                <h2 className="flex items-center gap-1.5 text-sm font-bold text-white">
                    <Wrench weight="light" className="h-4 w-4 text-white/50" /> Maintenance windows
                </h2>
                {isAdmin && !adding && (
                    <button onClick={() => { setAdding(true); setEditing(null); }} className="flex items-center gap-1.5 rounded-full bg-white/[0.04] px-3 py-1.5 text-xs font-medium text-white/70 ring-1 ring-white/10 hover:text-white">
                        <Plus weight="bold" className="h-3.5 w-3.5" /> Add
                    </button>
                )}
            </div>

            {adding && <div className="mb-3"><MaintenanceForm onDone={() => setAdding(false)} /></div>}

            {!windows || windows.length === 0 ? (
                <p className="text-xs text-white/40">No maintenance windows. Add one to silence alerts during planned work.</p>
            ) : (
                <div className="space-y-1.5">
                    {windows.map((w) =>
                        editing === w.id ? (
                            <MaintenanceForm key={w.id} initial={w} onDone={() => setEditing(null)} />
                        ) : (
                            <div key={w.id} className="flex items-center gap-2 rounded-xl px-3 py-2 text-xs ring-1 ring-white/[0.06]">
                                <div className="min-w-0 flex-1">
                                    <div className="flex items-center gap-2">
                                        <span className="truncate font-medium text-white/85">{w.name}</span>
                                        {w.active && <span className="shrink-0 rounded-full bg-amber-500/20 px-1.5 text-[10px] font-semibold text-amber-300 ring-1 ring-amber-400/20">active</span>}
                                        {!w.enabled && <span className="shrink-0 text-[10px] text-white/30">disabled</span>}
                                    </div>
                                    <div className="mt-0.5 truncate text-white/40">{fmtRange(w)} · {describeScope(w.scope, maps)}</div>
                                </div>
                                {isAdmin && (
                                    <div className="flex shrink-0 items-center gap-1">
                                        <button onClick={() => { setEditing(w.id); setAdding(false); }} className="rounded-lg p-1 text-white/40 hover:bg-white/5 hover:text-white/80"><PencilSimple weight="bold" className="h-3.5 w-3.5" /></button>
                                        <button onClick={() => del.mutate(w.id)} className="rounded-lg p-1 text-white/40 hover:bg-white/5 hover:text-rose-400"><Trash weight="bold" className="h-3.5 w-3.5" /></button>
                                    </div>
                                )}
                            </div>
                        ),
                    )}
                </div>
            )}
        </section>
    );
}

const CAUSE_LABEL: Record<string, string> = {
    provider: 'provider',
    saturated: 'saturated',
    path_change: 'path change',
    flapping: 'flapping',
    port_speed: 'port speed',
    failover: 'failover',
    restarting: 'restarting',
    segment: 'slow segment',
};

/**
 * Alerts grouped under an upstream alert (root_event_id) are folded into it: the root shows how many
 * are behind it, and they don't get rows of their own while it's listed.
 */
function foldGrouped(events: AlertEvent[]): { event: AlertEvent; behind: number }[] {
    const listed = new Set(events.map((e) => e.id));
    const behind = new Map<number, number>();
    for (const e of events) {
        if (e.root_event_id !== null && listed.has(e.root_event_id)) {
            behind.set(e.root_event_id, (behind.get(e.root_event_id) ?? 0) + 1);
        }
    }
    return events
        .filter((e) => e.root_event_id === null || !listed.has(e.root_event_id))
        .map((event) => ({ event, behind: behind.get(event.id) ?? 0 }));
}

/** Which alerts have their graphs open. */
function useOpenGraphs(): [Set<number>, (id: number) => void] {
    const [open, setOpen] = useState<Set<number>>(() => new Set());
    const toggle = (id: number) =>
        setOpen((cur) => {
            const next = new Set(cur);
            if (next.has(id)) next.delete(id);
            else next.add(id);
            return next;
        });
    return [open, toggle];
}

function GraphsToggle({ event, open, onToggle }: { event: AlertEvent; open: boolean; onToggle: () => void }) {
    if (!hasAlertGraphs(event)) return null;
    return (
        <button
            onClick={onToggle}
            aria-expanded={open}
            title={open ? 'Hide the graphs' : 'Show latency, loss and WAN traffic around this alert'}
            className={`shrink-0 rounded-md p-0.5 transition-colors ${open ? 'bg-emerald-500/10 text-emerald-300' : 'text-white/40 hover:bg-white/5 hover:text-white/80'}`}
        >
            <ChartLine weight="bold" className="h-3.5 w-3.5" />
        </button>
    );
}

/** What the policies on trial would have sent, so they can be judged before they go live. */
function TrialEvents({ events }: { events: AlertEvent[] | undefined }) {
    const [openGraphs, toggleGraphs] = useOpenGraphs();
    return (
        <section className={card}>
            <h2 className="text-sm font-bold text-white">Trial runs</h2>
            <p className="mb-3 text-[11px] text-white/35">What the policies on trial would have sent. Nothing here was delivered.</p>
            {!events || events.length === 0 ? (
                <p className="text-xs text-white/40">Nothing yet.</p>
            ) : (
                <div className="space-y-1.5">
                    {foldGrouped(events).slice(0, 30).map(({ event: e, behind }) => (
                        <div key={e.id}>
                            <div className="flex items-start gap-2 text-xs">
                                <span className={`mt-1 h-1.5 w-1.5 shrink-0 rounded-full ${e.status === 'resolved' ? 'bg-emerald-400' : 'bg-amber-400'}`} />
                                <span className="min-w-0 flex-1 text-white/75">
                                    {e.message}
                                    <span className="ml-1.5 text-white/35">
                                        {e.policy_name}
                                        {e.cause ? ` · ${CAUSE_LABEL[e.cause] ?? e.cause}` : ''}
                                        {behind > 0 ? ` · +${behind} behind it` : ''}
                                        {e.resolved_at ? ` · cleared ${relativeTime(e.resolved_at)}` : ''}
                                    </span>
                                </span>
                                <GraphsToggle event={e} open={openGraphs.has(e.id)} onToggle={() => toggleGraphs(e.id)} />
                                <span className="shrink-0 text-white/35">{relativeTime(e.fired_at)}</span>
                            </div>
                            {openGraphs.has(e.id) && <AlertGraphs event={e} />}
                        </div>
                    ))}
                </div>
            )}
        </section>
    );
}

/**
 * Site health's "slow to answer" list: devices slower than the rest of their site with nothing
 * around them slow too (their own reply delay, most likely), or at a site whose WAN was full. Not
 * alerted on: a list to look through, not a page.
 */
function SlowDevices({ enabled }: { enabled: boolean }) {
    const { data } = useSlowDevices(enabled);
    const devices = data?.devices ?? [];
    return (
        <section className={card}>
            <h2 className="text-sm font-bold text-white">Slow to answer</h2>
            <p className="mb-3 text-[11px] text-white/35">
                Slower than the rest of their site, with nothing around them slow too, so not alerted: often a device's own
                reply delay (a busy management CPU, a printer waking up).
                {data?.at ? ` Checked ${relativeTime(data.at)}.` : ''}
            </p>
            {devices.length === 0 ? (
                <p className="text-xs text-white/40">{data?.at ? 'Nothing slow right now.' : 'Waiting for the first check.'}</p>
            ) : (
                <div className="space-y-1">
                    {devices.slice(0, 25).map((d) => (
                        <button
                            key={d.device_id}
                            onClick={() => openDevicePage(d.device_id)}
                            title="Open the device page"
                            className="flex w-full items-center gap-2 rounded-md px-1 py-0.5 text-left text-xs hover:bg-white/[0.03]"
                        >
                            <span className="min-w-0 flex-1 truncate text-white/75">
                                {d.name ?? `device ${d.device_id}`}
                                {d.mgmt_ip && <span className="ml-1 text-white/35">{d.mgmt_ip}</span>}
                                <span className="ml-1.5 text-white/35">{d.site}</span>
                            </span>
                            {d.reason === 'wan_busy' && <span className="shrink-0 text-[10px] text-amber-300/80" title="The site's WAN was full, which slows everything behind it">WAN busy</span>}
                            <span className="shrink-0 font-mono tabular-nums text-white/60" title={`Fastest ${d.p10_ms} ms, usually ${d.usual_p10_ms} ms`}>
                                +{d.excess_ms} ms
                            </span>
                        </button>
                    ))}
                    {devices.length > 25 && <p className="px-1 text-[11px] text-white/35">and {devices.length - 25} more</p>}
                </div>
            )}
        </section>
    );
}

type AlertsTab = 'alerts' | 'templates';

/** The page's tab, kept in the URL (?tab=templates) so a link or a reload opens it. */
function useAlertsTab(): [AlertsTab, (t: AlertsTab) => void] {
    const read = (): AlertsTab => (new URLSearchParams(window.location.search).get('tab') === 'templates' ? 'templates' : 'alerts');
    const [tab, setTab] = useState<AlertsTab>(read);
    const change = (t: AlertsTab) => {
        setTab(t);
        window.history.replaceState(window.history.state, '', t === 'templates' ? `${window.location.pathname}?tab=templates` : window.location.pathname);
    };
    return [tab, change];
}

function AlertsTabs({ tab, onChange }: { tab: AlertsTab; onChange: (t: AlertsTab) => void }) {
    return (
        <div role="tablist" className="ml-auto flex gap-1">
            {(['alerts', 'templates'] as AlertsTab[]).map((t) => (
                <button
                    key={t}
                    role="tab"
                    aria-selected={tab === t}
                    onClick={() => onChange(t)}
                    className={`rounded-full px-3 py-1.5 text-xs font-medium ring-1 transition-colors ${
                        tab === t ? 'bg-emerald-500/10 text-emerald-300 ring-emerald-400/25' : 'text-white/50 ring-white/10 hover:text-white/85'
                    }`}
                >
                    {t === 'alerts' ? 'Alerts' : 'Templates'}
                </button>
            ))}
        </div>
    );
}

export function AlertsView() {
    const [tab, setTab] = useAlertsTab();
    return tab === 'templates' ? <AlertTemplatesPage tab={tab} onTab={setTab} /> : <AlertsMain tab={tab} onTab={setTab} />;
}

function AlertTemplatesPage({ tab, onTab }: { tab: AlertsTab; onTab: (t: AlertsTab) => void }) {
    const isAdmin = useIsAdmin();
    return (
        <div className="h-full overflow-y-auto p-6 lg:p-8">
            <div className="animate-rise mx-auto max-w-[1600px] space-y-6">
                <header className="flex items-center gap-3">
                    <span className="grid h-9 w-9 place-items-center rounded-xl bg-emerald-500/15 text-emerald-300 ring-1 ring-emerald-400/20">
                        <Bell weight="light" className="h-5 w-5" />
                    </span>
                    <div>
                        <h1 className="text-base font-bold tracking-tight text-white">Alerts</h1>
                        <p className="text-xs text-white/40">Message templates: Markdown with Liquid placeholders, for formatted email, Teams and Discord transports</p>
                    </div>
                    <AlertsTabs tab={tab} onChange={onTab} />
                </header>
                <TemplatesView isAdmin={isAdmin} />
            </div>
        </div>
    );
}

function AlertsMain({ tab, onTab }: { tab: AlertsTab; onTab: (t: AlertsTab) => void }) {
    const isAdmin = useIsAdmin();
    const { data: policies } = useAlertPolicies();
    const { data: maps } = useMaps(); // map names for the scope summaries
    const { data: transports } = useAlertTransports();
    const { data: events } = useAlertEvents();
    const onTrial = (policies ?? []).some((p) => p.params?.shadow);
    const { data: trialEvents } = useTrialAlertEvents(onTrial);
    const siteHealthOn = (policies ?? []).some((p) => p.condition === 'site_health' && p.enabled);
    const [policyDetails, togglePolicyDetails] = usePolicyDetails();
    const delPolicy = useDeleteAlertPolicy();
    const delTransport = useDeleteAlertTransport();
    const testTransport = useTestTransport();
    const ack = useAckAlertEvent();
    const [openGraphs, toggleGraphs] = useOpenGraphs();

    const [addingPolicy, setAddingPolicy] = useState(false);
    const [editingPolicy, setEditingPolicy] = useState<number | null>(null);
    const [addingTransport, setAddingTransport] = useState(false);
    const [editingTransport, setEditingTransport] = useState<number | null>(null);
    const [deletingPolicy, setDeletingPolicy] = useState<AlertPolicy | null>(null);
    const [deletingTransport, setDeletingTransport] = useState<AlertTransport | null>(null);

    return (
        <div className="h-full overflow-y-auto p-6 lg:p-8">
            <div className="animate-rise mx-auto max-w-2xl space-y-6">
                <header className="flex items-center gap-3">
                    <span className="grid h-9 w-9 place-items-center rounded-xl bg-emerald-500/15 text-emerald-300 ring-1 ring-emerald-400/20">
                        <Bell weight="light" className="h-5 w-5" />
                    </span>
                    <div>
                        <h1 className="text-base font-bold tracking-tight text-white">Alerts</h1>
                        <p className="text-xs text-white/40">Policies, transports &amp; recent alert events</p>
                    </div>
                    <AlertsTabs tab={tab} onChange={onTab} />
                </header>

                {/* Recent events */}
                <section className={card}>
                    <h2 className="mb-3 text-sm font-bold text-white">Recent</h2>
                    {!events || events.length === 0 ? (
                        <p className="text-xs text-white/40">No alerts yet.</p>
                    ) : (
                        <div className="space-y-1.5">
                            {foldGrouped(events).slice(0, 12).map(({ event: e, behind }) => (
                                <div key={e.id}>
                                    <div className="flex items-center gap-2 text-xs">
                                        <span className={`h-1.5 w-1.5 shrink-0 rounded-full ${e.status === 'firing' ? 'bg-rose-400' : 'bg-emerald-400'}`} />
                                        <span className="min-w-0 flex-1 truncate text-white/75">{e.message}</span>
                                        {behind > 0 && (
                                            <span className="shrink-0 text-white/40" title="Alerts grouped under this one, not sent on their own">
                                                +{behind} behind it
                                            </span>
                                        )}
                                        {e.acknowledged_at ? (
                                            <button
                                                onClick={() => ack.mutate(e.id)}
                                                title={`Acknowledged${e.acknowledged_by_name ? ` by ${e.acknowledged_by_name}` : ''} - click to clear`}
                                                className="shrink-0 rounded-full bg-emerald-500/15 px-2 py-0.5 text-[10px] font-medium text-emerald-300 ring-1 ring-emerald-400/25"
                                            >
                                                ✓ ack{e.acknowledged_by_name ? ` · ${e.acknowledged_by_name.split(' ')[0]}` : ''}
                                            </button>
                                        ) : e.status === 'firing' ? (
                                            <button
                                                onClick={() => ack.mutate(e.id)}
                                                className="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-medium text-white/45 ring-1 ring-white/10 transition hover:text-white/80"
                                            >
                                                Ack
                                            </button>
                                        ) : null}
                                        <GraphsToggle event={e} open={openGraphs.has(e.id)} onToggle={() => toggleGraphs(e.id)} />
                                        <span className="shrink-0 text-white/35">{relativeTime(e.fired_at)}</span>
                                    </div>
                                    {openGraphs.has(e.id) && <AlertGraphs event={e} />}
                                </div>
                            ))}
                        </div>
                    )}
                </section>

                {onTrial && <TrialEvents events={trialEvents} />}

                {siteHealthOn && <SlowDevices enabled={siteHealthOn} />}

                {/* Policies */}
                <section className={card}>
                    <div className="mb-3 flex items-center justify-between">
                        <h2 className="text-sm font-bold text-white">Policies</h2>
                        <div className="flex items-center gap-1.5">
                            <button
                                onClick={togglePolicyDetails}
                                aria-pressed={policyDetails}
                                title="Show or hide what each policy applies to, what makes it fire and where it sends"
                                className={`flex items-center gap-1.5 rounded-full px-2.5 py-1.5 text-xs font-medium ring-1 transition-colors ${
                                    policyDetails ? 'bg-emerald-500/10 text-emerald-300 ring-emerald-400/20' : 'text-white/40 ring-white/10 hover:text-white/80'
                                }`}
                            >
                                {policyDetails ? <Eye weight="bold" className="h-3.5 w-3.5" /> : <EyeSlash weight="bold" className="h-3.5 w-3.5" />} Details
                            </button>
                            {isAdmin && !addingPolicy && (
                                <button onClick={() => { setAddingPolicy(true); setEditingPolicy(null); }} className="flex items-center gap-1.5 rounded-full bg-white/[0.04] px-3 py-1.5 text-xs font-medium text-white/70 ring-1 ring-white/10 hover:text-white">
                                    <Plus weight="bold" className="h-3.5 w-3.5" /> Add
                                </button>
                            )}
                        </div>
                    </div>
                    {addingPolicy && <PolicyForm transports={transports ?? []} onDone={() => setAddingPolicy(false)} />}
                    <div className="mt-2 space-y-2">
                        {policies?.map((p) =>
                            editingPolicy === p.id ? (
                                <PolicyForm key={p.id} initial={p} transports={transports ?? []} onDone={() => setEditingPolicy(null)} />
                            ) : (
                                <PolicyRow
                                    key={p.id}
                                    policy={p}
                                    details={policyDetails}
                                    maps={maps}
                                    transports={transports}
                                    firing={p.firing_count ?? 0}
                                    isAdmin={isAdmin}
                                    onEdit={() => { setEditingPolicy(p.id); setAddingPolicy(false); }}
                                    onDelete={() => setDeletingPolicy(p)}
                                />
                            ),
                        )}
                        {policies && policies.length === 0 && !addingPolicy && <p className="text-xs text-white/40">No policies yet.</p>}
                    </div>
                </section>

                {/* Maintenance windows */}
                <MaintenanceSection isAdmin={isAdmin} />

                {/* Transports */}
                <section className={card}>
                    <div className="mb-3 flex items-center justify-between">
                        <div>
                            <h2 className="text-sm font-bold text-white">Transports</h2>
                            <p className="text-xs text-white/40">Email, Slack &amp; Teams - webhooks/addresses are encrypted, never shown.</p>
                        </div>
                        {isAdmin && !addingTransport && (
                            <button onClick={() => { setAddingTransport(true); setEditingTransport(null); }} className="flex items-center gap-1.5 rounded-full bg-white/[0.04] px-3 py-1.5 text-xs font-medium text-white/70 ring-1 ring-white/10 hover:text-white">
                                <Plus weight="bold" className="h-3.5 w-3.5" /> Add
                            </button>
                        )}
                    </div>
                    {addingTransport && <TransportForm onDone={() => setAddingTransport(false)} />}
                    <div className="mt-2 space-y-2">
                        {transports?.map((t) =>
                            editingTransport === t.id ? (
                                <TransportForm key={t.id} initial={t} onDone={() => setEditingTransport(null)} />
                            ) : (
                                <div key={t.id} className="flex items-center gap-2 rounded-xl bg-white/[0.02] px-3 py-2 text-sm ring-1 ring-white/[0.06]">
                                    <span className={`h-1.5 w-1.5 shrink-0 rounded-full ${t.enabled ? 'bg-emerald-400' : 'bg-white/20'}`} />
                                    <span className="min-w-0 flex-1 truncate text-white/85">
                                        {t.name}
                                        <span className="text-white/35">
                                            {' '}
                                            - {t.type}
                                            {t.format && ` · ${FORMAT_NAME[t.format]}`}
                                        </span>
                                    </span>
                                    {isAdmin && (
                                        <>
                                            <button
                                                onClick={() =>
                                                    testTransport.mutate(t.id, {
                                                        onSuccess: () => pushToast({ title: `Test sent to ${t.name}`, tone: 'info' }),
                                                        // The server names a fixable cause where it has one (NOCgenie's rejected token, say).
                                                        onError: (e) =>
                                                            pushToast({
                                                                title: `Test failed for ${t.name}`,
                                                                detail: (e as { response?: { data?: { error?: string } } })?.response?.data?.error,
                                                                tone: 'down',
                                                            }),
                                                    })
                                                }
                                                title="Send test"
                                                className={iconBtn}
                                            >
                                                <PaperPlaneTilt weight="bold" className="h-3.5 w-3.5" />
                                            </button>
                                            <button onClick={() => { setEditingTransport(t.id); setAddingTransport(false); }} className={iconBtn}>
                                                <PencilSimple weight="bold" className="h-3.5 w-3.5" />
                                            </button>
                                            <button onClick={() => setDeletingTransport(t)} className={`${iconBtn} hover:bg-rose-500/10 hover:text-rose-300`}>
                                                <Trash weight="bold" className="h-3.5 w-3.5" />
                                            </button>
                                        </>
                                    )}
                                </div>
                            ),
                        )}
                        {transports && transports.length === 0 && !addingTransport && <p className="text-xs text-white/40">No transports yet.</p>}
                    </div>
                </section>
            </div>

            {deletingPolicy && (
                <ConfirmDialog
                    title="Delete policy"
                    icon={<Trash weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Delete the policy <span className="font-semibold text-white/85">{deletingPolicy.name}</span>? This can't be undone.
                        </>
                    }
                    confirmLabel="Delete"
                    tone="danger"
                    busy={delPolicy.isPending}
                    onConfirm={() =>
                        delPolicy.mutate(deletingPolicy.id, {
                            onSuccess: () => setDeletingPolicy(null),
                            onError: () => {
                                pushToast({ title: 'Couldn\'t delete the policy', tone: 'down' });
                                setDeletingPolicy(null);
                            },
                        })
                    }
                    onClose={() => setDeletingPolicy(null)}
                />
            )}

            {deletingTransport && (
                <ConfirmDialog
                    title="Delete transport"
                    icon={<Trash weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Delete the transport <span className="font-semibold text-white/85">{deletingTransport.name}</span>? Alert policies using
                            it will stop delivering there.
                        </>
                    }
                    confirmLabel="Delete"
                    tone="danger"
                    busy={delTransport.isPending}
                    onConfirm={() =>
                        delTransport.mutate(deletingTransport.id, {
                            onSuccess: () => setDeletingTransport(null),
                            onError: () => {
                                pushToast({ title: 'Couldn\'t delete the transport', tone: 'down' });
                                setDeletingTransport(null);
                            },
                        })
                    }
                    onClose={() => setDeletingTransport(null)}
                />
            )}
        </div>
    );
}
