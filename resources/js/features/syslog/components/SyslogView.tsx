import { useEffect, useState } from 'react';
import { Copy, Scroll } from '@phosphor-icons/react';
import { useCurrentUser } from '../../auth/api/auth';
import { DevicePicker } from '../../../components/DevicePicker';
import { relativeTime } from '../../../lib/relativeTime';
import { pushToast } from '../../../lib/toast';
import { openDevicePage } from '../../device-page/lib/location';
import { useAssignSender, useSaveSyslogSetupSettings, useSyslogSenders, useSyslogSetupSettings, useSyslogStatus, type SyslogFilters, type SyslogSender } from '../api/syslog';
import { SyslogList } from './SyslogList';

type Tab = 'messages' | 'senders' | 'setup';

const pill = (active: boolean) =>
    `rounded-full px-3 py-1 text-xs font-medium transition-colors duration-200 ${
        active ? 'bg-white/10 text-white/90 ring-1 ring-white/15' : 'text-white/45 hover:text-white/75'
    }`;

const pickerCls = 'w-full rounded-lg bg-white/[0.04] px-2 py-1.5 text-xs text-white ring-1 ring-white/10 outline-none transition focus:ring-emerald-400/40';

/** The Syslog page (FR-41): received messages, who's sending them, and how to set senders up. */
export function SyslogView() {
    const [tab, setTab] = useState<Tab>('messages');
    // Picking "View messages" on a sender opens the list filtered to it. The key remounts the list
    // so it starts from that filter.
    const [preset, setPreset] = useState<{ key: number; filters: SyslogFilters } | null>(null);
    const status = useSyslogStatus();

    const showSender = (ip: string) => {
        setPreset({ key: Date.now(), filters: { sourceIp: ip, range: '7d' } });
        setTab('messages');
    };

    return (
        <div className="h-full overflow-y-auto p-6 lg:p-8">
            <div className="animate-rise">
                <header className="mb-6 flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-3">
                        <span className="grid h-9 w-9 place-items-center rounded-xl bg-sky-500/15 text-sky-300 ring-1 ring-sky-400/20">
                            <Scroll weight="light" className="h-5 w-5" />
                        </span>
                        <div>
                            <h1 className="text-base font-bold tracking-tight text-white">Syslog</h1>
                            <p className="text-xs text-white/40">Messages your devices send, newest first</p>
                        </div>
                    </div>
                    <div className="flex items-center gap-3">
                        {status.data && !status.data.running && (
                            <button onClick={() => setTab('setup')} className="rounded-full bg-amber-500/10 px-3 py-1 text-xs text-amber-300 ring-1 ring-amber-400/30">
                                Receiver not running
                            </button>
                        )}
                        <div className="flex items-center gap-0.5 rounded-full bg-white/5 p-0.5 ring-1 ring-white/10" role="tablist">
                            <button role="tab" aria-selected={tab === 'messages'} onClick={() => setTab('messages')} className={pill(tab === 'messages')}>
                                Messages
                            </button>
                            <button role="tab" aria-selected={tab === 'senders'} onClick={() => setTab('senders')} className={pill(tab === 'senders')}>
                                Senders
                                {(status.data?.unmatched_sources ?? 0) > 0 && (
                                    <span className="ml-1.5 rounded-full bg-amber-500/20 px-1.5 text-[10px] text-amber-200" title="Senders not matched to a device">
                                        {status.data?.unmatched_sources}
                                    </span>
                                )}
                            </button>
                            <button role="tab" aria-selected={tab === 'setup'} onClick={() => setTab('setup')} className={pill(tab === 'setup')}>
                                Setup
                            </button>
                        </div>
                    </div>
                </header>

                {tab === 'messages' && <SyslogList key={preset?.key ?? 0} initial={preset?.filters} />}
                {tab === 'senders' && <SendersPanel onShow={showSender} />}
                {tab === 'setup' && <SetupPanel />}
            </div>
        </div>
    );
}

function matchLabel(s: SyslogSender): { text: string; cls: string } {
    if (s.matched_by === 'assigned') return { text: 'assigned', cls: 'text-sky-300' };
    if (s.matched_by === 'management_ip') return { text: 'management IP', cls: 'text-white/45' };
    return { text: 'unmatched', cls: 'text-amber-300' };
}

function SendersPanel({ onShow }: { onShow: (ip: string) => void }) {
    const { data: me } = useCurrentUser();
    const { data: senders, isLoading } = useSyslogSenders();
    const assign = useAssignSender();
    const [editing, setEditing] = useState<number | null>(null);

    const save = (s: SyslogSender, deviceId: number | null) => {
        assign.mutate(
            { id: s.id, deviceId },
            {
                onSuccess: (r) => {
                    setEditing(null);
                    pushToast({
                        title: deviceId === null ? `${s.source_ip} unassigned` : `${s.source_ip} assigned`,
                        detail: r.messages_moved > 0 ? `${r.messages_moved.toLocaleString()} stored messages moved with it.` : undefined,
                        tone: 'info',
                    });
                },
                onError: () => pushToast({ title: "Couldn't save the assignment", tone: 'down' }),
            },
        );
    };

    if (isLoading) return <p className="px-1 text-sm text-white/40">Loading...</p>;
    if (!senders || senders.length === 0) {
        return (
            <div className="grid place-items-center rounded-2xl bg-white/[0.02] py-16 text-center ring-1 ring-white/[0.06]">
                <p className="text-sm text-white/45">Nothing has sent syslog yet. See Setup for how to point a device here.</p>
            </div>
        );
    }

    return (
        <>
            <p className="mb-3 px-1 text-xs text-white/45">
                Each sender is matched to the device whose management IP it is. Assign a sender that isn't (a router behind NAT, or one sending from another
                interface) and its messages, past and future, go to that device.
            </p>
            <div className="overflow-x-auto rounded-2xl ring-1 ring-white/[0.06]">
                <table className="w-full min-w-[44rem] text-left text-sm">
                    <thead className="bg-white/[0.03] text-[11px] uppercase tracking-wide text-white/40">
                        <tr>
                            <th className="px-3 py-2.5 font-medium">Sender</th>
                            <th className="px-3 py-2.5 font-medium">Device</th>
                            <th className="px-3 py-2.5 font-medium">Messages</th>
                            <th className="px-3 py-2.5 font-medium">Last seen</th>
                            <th className="px-3 py-2.5 font-medium" />
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-white/[0.04]">
                        {senders.map((s) => {
                            const how = matchLabel(s);
                            return (
                                <tr key={s.id} className="align-middle">
                                    <td className="px-3 py-2">
                                        <span className="font-mono text-xs text-white/85">{s.source_ip}</span>
                                        {s.last_hostname && <span className="block text-[11px] text-white/40">{s.last_hostname}</span>}
                                    </td>
                                    <td className="px-3 py-2 text-xs">
                                        {editing === s.id ? (
                                            <div className="flex items-center gap-2">
                                                <div className="w-56">
                                                    <DevicePicker
                                                        value={s.device_id !== null ? { id: s.device_id, name: s.device_name ?? `device ${s.device_id}` } : null}
                                                        onChange={(d) => save(s, d?.id ?? null)}
                                                        placeholder="Pick a device"
                                                        disabled={assign.isPending}
                                                        className={pickerCls}
                                                    />
                                                </div>
                                                <button onClick={() => setEditing(null)} className="text-white/45 hover:text-white/80">
                                                    Cancel
                                                </button>
                                            </div>
                                        ) : (
                                            <>
                                                {s.device_id !== null ? (
                                                    <button onClick={() => openDevicePage(s.device_id as number)} className="font-medium text-white/85 hover:text-emerald-300 hover:underline">
                                                        {s.device_name ?? `device ${s.device_id}`}
                                                    </button>
                                                ) : null}
                                                <span className={`${s.device_id !== null ? 'ml-2 ' : ''}text-[11px] ${how.cls}`}>{how.text}</span>
                                            </>
                                        )}
                                    </td>
                                    <td className="px-3 py-2 text-xs tabular-nums text-white/60">{s.message_count.toLocaleString()}</td>
                                    <td className="whitespace-nowrap px-3 py-2 text-xs text-white/50">{s.last_seen_at ? relativeTime(s.last_seen_at) : '–'}</td>
                                    <td className="whitespace-nowrap px-3 py-2 text-right text-xs">
                                        <button onClick={() => onShow(s.source_ip)} className="text-white/55 hover:text-white/90">
                                            View messages
                                        </button>
                                        {me?.is_admin && editing !== s.id && (
                                            <>
                                                <button onClick={() => setEditing(s.id)} className="ml-3 text-emerald-300/80 hover:text-emerald-200">
                                                    {s.assigned_device_id !== null ? 'Change' : 'Assign'}
                                                </button>
                                                {s.assigned_device_id !== null && (
                                                    <button onClick={() => save(s, null)} disabled={assign.isPending} className="ml-3 text-white/45 hover:text-rose-300">
                                                        Unassign
                                                    </button>
                                                )}
                                            </>
                                        )}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
        </>
    );
}

function Stat({ label, value }: { label: string; value: string }) {
    return (
        <div className="rounded-xl bg-white/[0.03] px-3 py-2 ring-1 ring-white/[0.06]">
            <p className="text-[10px] uppercase tracking-wide text-white/35">{label}</p>
            <p className="mt-0.5 text-sm font-medium tabular-nums text-white/85">{value}</p>
        </div>
    );
}

function CodeBlock({ code }: { code: string }) {
    return (
        <div className="relative">
            <pre className="overflow-x-auto rounded-xl bg-black/30 p-3 pr-10 font-mono text-[11px] leading-relaxed text-white/80 ring-1 ring-white/[0.06]">{code}</pre>
            <button
                onClick={() => {
                    void navigator.clipboard?.writeText(code);
                    pushToast({ title: 'Copied', tone: 'info' });
                }}
                title="Copy"
                aria-label="Copy"
                className="absolute right-2 top-2 rounded-lg p-1.5 text-white/40 hover:bg-white/5 hover:text-white/80"
            >
                <Copy className="h-3.5 w-3.5" />
            </button>
        </div>
    );
}

function SetupPanel() {
    const { data: s, isLoading } = useSyslogStatus();
    const host = window.location.hostname;
    if (isLoading || !s) return <p className="px-1 text-sm text-white/40">Loading...</p>;

    const routeros = [
        '/system logging action',
        `add name=mymate target=remote remote=${host} remote-port=514 src-address=<this router's management IP> bsd-syslog=yes syslog-facility=daemon`,
        '/system logging',
        'add action=mymate topics=info',
        'add action=mymate topics=warning',
        'add action=mymate topics=error',
        'add action=mymate topics=critical',
    ].join('\n');
    const linux = `echo '*.* @${host}:514' > /etc/rsyslog.d/90-mymate.conf   # @@ for TCP\nsystemctl restart rsyslog`;

    return (
        <div className="grid gap-4 lg:grid-cols-2">
            <section className="rounded-2xl bg-white/[0.02] p-4 ring-1 ring-white/[0.06]">
                <h2 className="mb-3 flex items-center gap-2 text-sm font-semibold text-white">
                    <span className={`h-2 w-2 rounded-full ${s.running ? 'bg-emerald-400' : 'bg-amber-400'}`} aria-hidden="true" />
                    Receiver {s.running ? 'running' : 'not running'}
                </h2>
                {!s.running && (
                    <p className="mb-3 text-xs text-amber-200/80">
                        No heartbeat from the <code className="font-mono">mymate:syslog</code> service
                        {s.last_heartbeat_at ? ` since ${relativeTime(s.last_heartbeat_at)}` : ''}. Start it (supervisor, systemd or the Docker image run it for you), and
                        check its log if it won't stay up: another syslog server holding the port shows as “address in use”.
                    </p>
                )}
                <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                    <Stat label="Listening on" value={`${s.port}/udp${s.tcp ? ' + tcp' : ''}`} />
                    <Stat label="Last minute" value={`${s.last_minute.toLocaleString()} msgs`} />
                    <Stat label="Last message" value={s.last_message_at ? relativeTime(s.last_message_at) : 'never'} />
                    <Stat label="Senders" value={`${s.sources}${s.unmatched_sources > 0 ? ` (${s.unmatched_sources} unmatched)` : ''}`} />
                    <Stat label="Dropped" value={s.dropped.toLocaleString()} />
                    <Stat label="Kept for" value={`${s.retention_days} days`} />
                </div>
                <p className="mt-3 text-xs text-white/40">
                    Up to {s.max_rate.toLocaleString()} messages a second are accepted; past that they're dropped and counted.{' '}
                    {s.store_unmatched ? 'Messages from senders that aren’t a device are kept as unmatched.' : 'Messages from senders that aren’t a device are dropped.'} Retention is under
                    Settings → Engine.
                </p>
            </section>

            <section className="rounded-2xl bg-white/[0.02] p-4 ring-1 ring-white/[0.06]">
                <h2 className="mb-1 text-sm font-semibold text-white">Send from MikroTik RouterOS</h2>
                <p className="mb-3 text-xs text-white/45">
                    Set <code className="font-mono">src-address</code> to the router's management IP so its messages match the device even when they leave by another interface.
                    On RouterOS 7.18 and later use <code className="font-mono">remote-log-format=syslog</code> instead of <code className="font-mono">bsd-syslog=yes</code>.
                </p>
                <CodeBlock code={routeros} />
                <h2 className="mb-1 mt-4 text-sm font-semibold text-white">Send from Linux (rsyslog)</h2>
                <CodeBlock code={linux} />
                <p className="mt-3 text-xs text-white/40">
                    These send to port 514. The Docker image and the .deb/LXC appliance take 514 for you; on a manual install, point devices at {s.port} or redirect 514 to it (see SYSLOG.md).
                </p>
            </section>

            <AutoSetupCard />

            <section className="rounded-2xl bg-white/[0.02] p-4 ring-1 ring-white/[0.06]">
                <h2 className="mb-1 text-sm font-semibold text-white">Alert on messages</h2>
                <p className="text-xs text-white/45">
                    To be notified when a message arrives (failed logins, a neighbour going down, a duplicate address), add a
                    policy under Alerts with the condition <span className="text-white/70">Syslog message matches</span>. It is
                    scoped and delivered like any other alert, and a burst of matching lines sends one alert.
                </p>
            </section>
        </div>
    );
}

/**
 * Automatic setup for MikroTik devices (FR-43): the address routers send to, its port, and
 * whether new RouterOS devices are set up as they're added. Admins edit; others read.
 */
function AutoSetupCard() {
    const { data: me } = useCurrentUser();
    const isAdmin = me?.is_admin === true;
    const { data } = useSyslogSetupSettings();
    const save = useSaveSyslogSetupSettings();
    const [address, setAddress] = useState('');
    const [port, setPort] = useState('514');
    const [auto, setAuto] = useState(false);

    useEffect(() => {
        if (!data) return;
        setAddress(data.advertise_address ?? '');
        setPort(String(data.advertise_port));
        setAuto(data.auto_setup);
    }, [data]);

    const field = 'rounded-lg bg-white/[0.04] px-2.5 py-1.5 text-sm text-white ring-1 ring-white/10 outline-none transition placeholder:text-white/30 focus:ring-emerald-400/40 disabled:opacity-60';
    const dirty = data !== undefined && ((data.advertise_address ?? '') !== address.trim() || String(data.advertise_port) !== port || data.auto_setup !== auto);

    const submit = () =>
        save.mutate(
            { advertise_address: address.trim() || null, advertise_port: Number(port) || 514, auto_setup: auto },
            {
                onSuccess: () => pushToast({ title: 'Syslog setup settings saved', tone: 'info' }),
                onError: (e: unknown) => {
                    const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message;
                    pushToast({ title: "Couldn't save", detail: msg, tone: 'down' });
                },
            },
        );

    return (
        <section className="rounded-2xl bg-white/[0.02] p-4 ring-1 ring-white/[0.06] lg:col-span-2">
            <h2 className="mb-1 text-sm font-semibold text-white">Automatic setup for MikroTik devices</h2>
            <p className="mb-3 text-xs text-white/45">
                My Mate can point a MikroTik's logging here itself, over the RouterOS API: from a device's Syslog tab, for a selection on the Devices page, or for every
                RouterOS device as it's added. It needs the device's RouterOS API login (one that can write config) and its API port reachable from this server. Devices
                polled through a remote agent, and non-MikroTik gear, still use the commands above.
            </p>
            <div className="flex flex-wrap items-end gap-3">
                <label className="text-xs text-white/55">
                    <span className="mb-1 block">Address devices send to</span>
                    <input value={address} onChange={(e) => setAddress(e.target.value)} placeholder="e.g. 10.178.0.49" disabled={!isAdmin} className={`${field} w-48 font-mono`} />
                </label>
                <label className="text-xs text-white/55">
                    <span className="mb-1 block">Port</span>
                    <input value={port} onChange={(e) => setPort(e.target.value.replace(/[^0-9]/g, ''))} disabled={!isAdmin} className={`${field} w-20 font-mono`} />
                </label>
                <label className="flex cursor-pointer items-center gap-2 pb-2 text-xs text-white/70">
                    <input type="checkbox" checked={auto} onChange={(e) => setAuto(e.target.checked)} disabled={!isAdmin} className="accent-emerald-400" />
                    Set up syslog on new RouterOS devices as they're added
                </label>
                {isAdmin && (
                    <button
                        onClick={submit}
                        disabled={!dirty || save.isPending}
                        className="mb-0.5 rounded-full bg-emerald-500/15 px-3 py-1.5 text-xs font-medium text-emerald-200 ring-1 ring-emerald-400/25 transition hover:bg-emerald-500/25 disabled:opacity-40"
                    >
                        {save.isPending ? 'Saving…' : 'Save'}
                    </button>
                )}
            </div>
            <p className="mt-2 text-xs text-white/35">
                Use an IP address the routers can reach (this server's address on their network, or its VPN address). My Mate can't tell which of its addresses that
                is. With no address set, automatic setup is off.
            </p>
        </section>
    );
}
