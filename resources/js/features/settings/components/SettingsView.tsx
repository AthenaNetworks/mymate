import { useEffect, useState } from 'react';
import { ArrowsClockwise, ArrowRight, Broadcast, Buildings, ChartLine, Check, CloudArrowDown, Copy, DotsNine, Envelope, Eye, EyeSlash, Fingerprint, FloppyDisk, Gauge, GearSix, GlobeHemisphereWest, IdentificationBadge, Info, Key, LockKey, Palette, PaperPlaneTilt, Plus, PencilSimple, PlugsConnected, ShieldCheck, SpeakerHigh, Terminal, Trash, UsersFour, UsersThree, X } from '@phosphor-icons/react';
import { Toggle } from '../../../components/Toggle';
import { usePasskeys, useRegisterPasskey, useDeletePasskey, useGenerateRecoveryCodes, useSecuritySettings, useUpdateSecuritySettings, type Passkey } from '../../auth/api/passkeys';
import { passkeysSupported } from '../../auth/lib/passkey';
import { useSettings, useUpdateSettings } from '../api/getSettings';
import { useUpdateCheck } from '../api/updateCheck';
import { useSystemStatus, type StatusLevel } from '../api/systemStatus';
import { SensorsSection } from './SensorsSection';
import { WallEmbedSection } from './WallEmbedSection';
import { PausedDevicesSection } from './PausedDevicesSection';
import { CmrControllerSection } from './CmrControllerSection';
import { SoundsSection } from './SoundsSection';
import { SiteKindsSection } from './SiteKindsSection';
import { PollingLoadSection } from './PollingLoadSection';
import { useCredentials, useSaveCredential, useDeleteCredential, type CredentialInput } from '../api/credentials';
import { useMailSettings, useUpdateMailSettings, useTestMail, type MailSettingsInput } from '../api/mailSettings';
import { useSsoSettings, useTestSso, useUpdateSsoSettings, type SsoSettingsInput, type SsoTestResult } from '../api/ssoSettings';
import { useBackupSettings, useUpdateBackupSettings, useTestBackupEngine, type BackupSettingsInput } from '../api/backupSettings';
import { useAgents, useEnrolAgent, useDeleteAgent, useUpgradeAgent } from '../api/agents';
import { useApiTokens, useCreateApiToken, useDeleteApiToken, type ApiToken } from '../api/apiTokens';
import { useGraphStyleDefaults, useUpdateGraphStyleDefaults } from '../../graphs/api/graphs';
import { GRAPH_PALETTE } from '../../graphs/components/GraphChart';
import { useFactoryReset } from '../api/factoryReset';
import { useUsers, useSaveUser, useDeleteUser, useResetPasskeys, type UserInput } from '../api/users';
import { useUserGroups, useSaveUserGroup, useDeleteUserGroup, type UserGroupInput } from '../api/userGroups';
import { useMaps } from '../../maps/api/maps';
import { useCurrentUser, useIsAdmin, useUpdatePassword } from '../../auth/api/auth';
import { ConfirmDialog } from '../../../components/Dialog';
import { pushToast } from '../../../lib/toast';
import { validationMessage } from '../../../lib/apiClient';
import type { AgentUpgrade, Credential, EngineSetting, GraphColorMode, Operator, OperatorGroup, RestrictedPermission } from '../../../types';
import { relativeTime } from '../../../lib/relativeTime';
import { NAVIGATE_EVENT, MAP_GRID_DEFAULT_COLOR, MAP_GRID_DEFAULT_SIZE, MAP_GRID_MAX, MAP_GRID_MIN, clampGridSize, setMapGrid, setMapGridColor, setMapGridSize, useMapGrid, useMapGridColor, useMapGridSize } from '../../../lib/shellStore';

const field =
    'w-full rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none ' +
    // [color-scheme:dark] makes native controls (the <select> option popup, number spinners)
    // render dark - without it the browser draws the option list white-on-white in dark mode.
    'placeholder:text-white/30 [color-scheme:dark] ' +
    'transition duration-300 ease-fluid focus:bg-white/[0.05] focus:ring-2 focus:ring-emerald-400/60';

// Narrow numeric input - NOT `field` (its w-full would stretch full width and crush the label).
const numField =
    'w-24 shrink-0 rounded-xl bg-white/[0.03] px-3 py-2 text-right text-sm tabular-nums text-white ring-1 ring-white/10 ' +
    'outline-none transition duration-300 ease-fluid focus:bg-white/[0.05] focus:ring-2 focus:ring-emerald-400/60';

// min-w-0: every section is a direct grid item below - without it, a grid item defaults
// to min-width:auto (its content\'s min-content size), which can blow the column wider than
// the viewport regardless of internal truncation.
const card = 'min-w-0 rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';

// The server sends a number, but older ones sent the cached string ("1.3"), which crashed the tab (#58).
function formatAgentLatency(raw: number | string): string {
    const ms = Number(raw);
    return ms < 10 ? ms.toFixed(1) : String(Math.round(ms));
}

/**
 * The editable tunables of one Settings tab (`section`): the engine's cadence and retention, or
 * the Geo map's. They share one store and endpoint; each tab saves only its own.
 */
function EngineSettings({ section = 'engine' }: { section?: 'engine' | 'geomap' }) {
    const { data: all } = useSettings();
    const settings = all?.filter((s) => (s.section ?? 'engine') === section);
    const update = useUpdateSettings();
    const [draft, setDraft] = useState<Record<string, number>>({});
    // A value the server would refuse is flagged here, before Save. `zero_off` settings also take 0 (off).
    const outOfRange = (s: EngineSetting, v: number) =>
        !Number.isInteger(v) || (!(s.zero_off && v === 0) && (v < s.min || v > s.max));
    const invalid = (settings ?? []).filter((s) => outOfRange(s, draft[s.key] ?? s.value));

    function save() {
        if (!settings || invalid.length) return;
        const payload = settings.map((s) => ({ key: s.key, value: draft[s.key] ?? s.value }));
        update.mutate(payload, {
            onSuccess: () => {
                setDraft({});
                pushToast({ title: 'Settings saved', detail: section === 'engine' ? 'Applies within one loop cycle.' : undefined, tone: 'info' });
            },
            onError: () => pushToast({ title: 'Couldn\'t save settings', tone: 'down' }),
        });
    }

    return (
        <section className={card}>
            {section === 'engine' ? (
                <>
                    <h2 className="mb-1 text-sm font-bold text-white">Engine cadence &amp; retention</h2>
                    <p className="mb-4 text-xs text-white/40">Changes apply within one loop cycle - no worker restart needed.</p>
                </>
            ) : (
                <>
                    <h2 className="mb-1 text-sm font-bold text-white">Geo map</h2>
                    <p className="mb-4 text-xs text-white/40">For everyone's Geo page. Pages already open pick up a change within ten minutes.</p>
                </>
            )}
            <div className="space-y-3">
                {settings?.map((s) => {
                    const bad = invalid.includes(s);
                    const note = bad
                        ? s.zero_off
                            ? `Use 0 to turn it off, or ${s.min} to ${s.max}.`
                            : `Use ${s.min} to ${s.max}.`
                        : s.hint;
                    return (
                        <div key={s.key}>
                            <label className="flex items-center justify-between gap-4">
                                <span className="min-w-0 flex-1 text-sm text-white/70">{s.label}</span>
                                <input
                                    type="number"
                                    min={s.zero_off ? 0 : s.min}
                                    max={s.max}
                                    value={draft[s.key] ?? s.value}
                                    onChange={(e) => setDraft((d) => ({ ...d, [s.key]: Number(e.target.value) }))}
                                    aria-invalid={bad || undefined}
                                    className={`${numField} ${bad ? 'ring-2! ring-rose-500/60!' : ''}`}
                                />
                            </label>
                            {note && <p className={`mt-1 pr-28 text-xs leading-relaxed ${bad ? 'text-rose-300' : 'text-white/45'}`}>{note}</p>}
                        </div>
                    );
                })}
            </div>
            <div className="mt-4 flex justify-end">
                <button
                    onClick={save}
                    disabled={update.isPending || invalid.length > 0}
                    className="rounded-full bg-emerald-500 px-5 py-2 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {update.isPending ? 'Saving...' : 'Save settings'}
                </button>
            </div>
        </section>
    );
}

function MailServerSection() {
    const { data: mail } = useMailSettings();
    const update = useUpdateMailSettings();
    const test = useTestMail();
    const [form, setForm] = useState<MailSettingsInput>({ host: '', port: 587, encryption: 'tls', username: '', from_address: '', from_name: 'My Mate' });
    const [password, setPassword] = useState('');
    const [testTo, setTestTo] = useState('');

    // Seed the form once the stored config loads (password stays blank - write-only).
    useEffect(() => {
        if (mail) setForm({ host: mail.host, port: mail.port, encryption: mail.encryption, username: mail.username, from_address: mail.from_address, from_name: mail.from_name });
    }, [mail]);
    const set = <K extends keyof MailSettingsInput>(k: K, v: MailSettingsInput[K]) => setForm((f) => ({ ...f, [k]: v }));

    function save() {
        update.mutate(
            { ...form, password: password || undefined }, // blank = keep stored secret
            {
                onSuccess: () => {
                    setPassword('');
                    pushToast({ title: 'Mail server saved', detail: 'Used for email alert notifications.', tone: 'info' });
                },
                onError: (e: unknown) => pushToast({ title: 'Couldn\'t save mail server', detail: validationMessage(e), tone: 'down' }),
            },
        );
    }

    function sendTest() {
        test.mutate(testTo, {
            onSuccess: () => pushToast({ title: 'Test email sent', detail: `Check ${testTo}.`, tone: 'up' }),
            onError: (e: unknown) => {
                const detail = (e as { response?: { data?: { error?: string } } })?.response?.data?.error;
                pushToast({ title: 'Test email failed', detail, tone: 'down' });
            },
        });
    }

    return (
        <section className={card}>
            <div className="mb-4 flex items-center gap-2">
                <Envelope weight="light" className="h-4 w-4 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Outgoing mail server (SMTP)</h2>
                    <p className="text-xs text-white/40">Used to deliver email alert notifications. Password is encrypted &amp; never shown.</p>
                </div>
            </div>

            <div className="space-y-2.5">
                <div className="flex gap-2.5">
                    <input className={field} placeholder="SMTP host (e.g. smtp.gmail.com)" value={form.host} onChange={(e) => set('host', e.target.value)} />
                    <input
                        className={`${numField} text-left`}
                        type="number"
                        placeholder="587"
                        value={form.port}
                        onChange={(e) => set('port', Number(e.target.value))}
                    />
                    <select className="w-28 shrink-0 rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60" value={form.encryption} onChange={(e) => set('encryption', e.target.value as MailSettingsInput['encryption'])}>
                        <option value="tls">TLS</option>
                        <option value="ssl">SSL</option>
                        <option value="none">None</option>
                    </select>
                </div>
                <input className={field} placeholder="Username (optional)" value={form.username ?? ''} onChange={(e) => set('username', e.target.value)} />
                <input
                    className={field}
                    type="password"
                    placeholder={mail?.password_set ? 'Password (leave blank to keep)' : 'Password'}
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                />
                <div className="flex gap-2.5">
                    <input className={field} type="email" placeholder="From address (alerts@yourco.com)" value={form.from_address} onChange={(e) => set('from_address', e.target.value)} />
                    <input className={field} placeholder="From name" value={form.from_name ?? ''} onChange={(e) => set('from_name', e.target.value)} />
                </div>
            </div>

            <div className="mt-4 flex items-center justify-between gap-3">
                <div className="flex min-w-0 flex-1 items-center gap-2">
                    <input className={field} type="email" placeholder="Send a test email to..." value={testTo} onChange={(e) => setTestTo(e.target.value)} />
                    <button
                        onClick={sendTest}
                        disabled={test.isPending || !testTo || !mail?.configured}
                        title={mail?.configured ? 'Send a test email' : 'Save the server first'}
                        className="flex shrink-0 items-center gap-1.5 rounded-full bg-white/[0.04] px-3 py-2 text-xs font-medium text-white/70 ring-1 ring-white/10 transition hover:text-white disabled:opacity-40"
                    >
                        <PaperPlaneTilt weight="bold" className="h-3.5 w-3.5" /> {test.isPending ? 'Sending...' : 'Test'}
                    </button>
                </div>
                <button
                    onClick={save}
                    disabled={update.isPending || form.host === '' || form.from_address === ''}
                    className="shrink-0 rounded-full bg-emerald-500 px-5 py-2 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {update.isPending ? 'Saving...' : 'Save server'}
                </button>
            </div>
        </section>
    );
}

/**
 * Config-backup engine (Rusted) connection settings. The API token +
 * default SSH password are write-only (blank = keep). "Test" pings Rusted\'s /healthz. The
 * default SSH login is only used for devices whose own credential can\'t be reused for SSH.
 */
function BackupEngineSection() {
    const { data: cfg } = useBackupSettings();
    const update = useUpdateBackupSettings();
    const test = useTestBackupEngine();
    const [form, setForm] = useState<BackupSettingsInput>({ api_url: 'http://127.0.0.1:8410', timeout: 120, ssh_username: '' });
    const [token, setToken] = useState('');
    const [sshPassword, setSshPassword] = useState('');

    useEffect(() => {
        if (cfg) setForm({ api_url: cfg.api_url, timeout: cfg.timeout, ssh_username: cfg.ssh_username });
    }, [cfg]);
    const set = <K extends keyof BackupSettingsInput>(k: K, v: BackupSettingsInput[K]) => setForm((f) => ({ ...f, [k]: v }));

    function save() {
        update.mutate(
            { ...form, api_token: token || undefined, ssh_password: sshPassword || undefined },
            {
                onSuccess: () => {
                    setToken('');
                    setSshPassword('');
                    pushToast({ title: 'Backup engine saved', detail: 'Used to capture device configs over SSH.', tone: 'info' });
                },
                onError: (e: unknown) => pushToast({ title: 'Couldn\'t save backup engine', detail: validationMessage(e), tone: 'down' }),
            },
        );
    }

    function runTest() {
        test.mutate(undefined, {
            onSuccess: (r) =>
                pushToast(
                    r.ok
                        ? { title: 'Backup engine reachable', detail: 'Rusted answered on the configured URL.', tone: 'up' }
                        : { title: 'Backup engine unreachable', detail: 'Check the URL/token and that Rusted is running.', tone: 'down' },
                ),
            onError: () => pushToast({ title: 'Backup engine unreachable', tone: 'down' }),
        });
    }

    return (
        <section className={card}>
            <div className="mb-4 flex items-center gap-2">
                <FloppyDisk weight="light" className="h-4 w-4 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Config backup engine (Rusted)</h2>
                    <p className="text-xs text-white/40">Captures device configs over SSH &amp; versions them in git. Token &amp; SSH password are encrypted &amp; never shown.</p>
                </div>
            </div>

            <div className="space-y-2.5">
                <div className="flex gap-2.5">
                    <input className={field} placeholder="Rusted API URL (http://127.0.0.1:8410)" value={form.api_url} onChange={(e) => set('api_url', e.target.value)} />
                    <input
                        className={`${numField} text-left`}
                        type="number"
                        placeholder="120"
                        title="Per-call timeout (seconds)"
                        value={form.timeout ?? 120}
                        onChange={(e) => set('timeout', Number(e.target.value))}
                    />
                </div>
                <input
                    className={field}
                    type="password"
                    placeholder={cfg?.api_token_set ? 'API token (leave blank to keep)' : 'API bearer token'}
                    value={token}
                    onChange={(e) => setToken(e.target.value)}
                />
                <p className="pt-1 text-[10px] font-medium uppercase tracking-[0.16em] text-white/25">Default SSH login (fallback)</p>
                <input className={field} placeholder="SSH username (optional - used when a device has no reusable login)" value={form.ssh_username ?? ''} onChange={(e) => set('ssh_username', e.target.value)} />
                <input
                    className={field}
                    type="password"
                    placeholder={cfg?.ssh_password_set ? 'SSH password (leave blank to keep)' : 'SSH password'}
                    value={sshPassword}
                    onChange={(e) => setSshPassword(e.target.value)}
                />
            </div>

            <div className="mt-4 flex items-center justify-between gap-3">
                <button
                    onClick={runTest}
                    disabled={test.isPending || !cfg?.configured}
                    title={cfg?.configured ? 'Check Rusted is reachable' : 'Save the URL + token first'}
                    className="flex shrink-0 items-center gap-1.5 rounded-full bg-white/[0.04] px-3 py-2 text-xs font-medium text-white/70 ring-1 ring-white/10 transition hover:text-white disabled:opacity-40"
                >
                    <PaperPlaneTilt weight="bold" className="h-3.5 w-3.5" /> {test.isPending ? 'Testing...' : 'Test connection'}
                </button>
                <button
                    onClick={save}
                    disabled={update.isPending || form.api_url === ''}
                    className="shrink-0 rounded-full bg-emerald-500 px-5 py-2 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {update.isPending ? 'Saving...' : 'Save engine'}
                </button>
            </div>
        </section>
    );
}

function CredentialForm({ initial, onDone }: { initial?: Credential; onDone: () => void }) {
    const save = useSaveCredential();
    const [form, setForm] = useState<CredentialInput>({
        id: initial?.id,
        name: initial?.name ?? '',
        type: initial?.type ?? 'snmp',
        api_port: initial?.api_port ?? 8728,
        // SNMP version + non-secret v3 params pre-populate on edit; passphrases start blank.
        snmp_version: initial?.snmp_version ?? '2c',
        snmp_sec_name: initial?.snmp_sec_name ?? '',
        snmp_sec_level: initial?.snmp_sec_level ?? 'authPriv',
        snmp_auth_protocol: initial?.snmp_auth_protocol ?? 'SHA',
        snmp_priv_protocol: initial?.snmp_priv_protocol ?? 'AES',
    });
    const set = <K extends keyof CredentialInput>(k: K, v: CredentialInput[K]) => setForm((f) => ({ ...f, [k]: v }));
    const keepHint = initial ? 'leave blank to keep' : '';

    function submit() {
        save.mutate(form, {
            onSuccess: () => {
                pushToast({ title: initial ? 'Credential updated' : 'Credential added', tone: 'info' });
                onDone();
            },
            onError: () => pushToast({ title: 'Couldn\'t save credential', tone: 'down' }),
        });
    }

    return (
        <div className="space-y-2.5 rounded-xl bg-white/[0.03] p-3 ring-1 ring-white/10">
            <input className={field} placeholder="Name" value={form.name} onChange={(e) => set('name', e.target.value)} />
            <select className={field} value={form.type} onChange={(e) => set('type', e.target.value as 'snmp' | 'routeros' | 'ssh')}>
                <option value="snmp">SNMP</option>
                <option value="routeros">RouterOS API</option>
                <option value="ssh">SSH (for backups)</option>
            </select>
            {form.type === 'snmp' ? (
                <>
                    <select className={field} value={form.snmp_version ?? '2c'} onChange={(e) => set('snmp_version', e.target.value as CredentialInput['snmp_version'])}>
                        <option value="2c">SNMP v2c</option>
                        <option value="1">SNMP v1</option>
                        <option value="3">SNMP v3</option>
                    </select>
                    {form.snmp_version === '3' ? (
                        <>
                            <input
                                className={field}
                                placeholder="Security (user) name"
                                value={form.snmp_sec_name ?? ''}
                                onChange={(e) => set('snmp_sec_name', e.target.value)}
                            />
                            <select className={field} value={form.snmp_sec_level ?? 'authPriv'} onChange={(e) => set('snmp_sec_level', e.target.value as CredentialInput['snmp_sec_level'])}>
                                <option value="authPriv">authPriv (auth + encrypt)</option>
                                <option value="authNoPriv">authNoPriv (auth only)</option>
                                <option value="noAuthNoPriv">noAuthNoPriv</option>
                            </select>
                            {form.snmp_sec_level !== 'noAuthNoPriv' && (
                                <div className="grid grid-cols-2 gap-2">
                                    <select className={field} value={form.snmp_auth_protocol ?? 'SHA'} onChange={(e) => set('snmp_auth_protocol', e.target.value)}>
                                        {['SHA', 'MD5', 'SHA-256', 'SHA-512', 'SHA-224', 'SHA-384'].map((p) => <option key={p} value={p}>{p}</option>)}
                                    </select>
                                    <input
                                        className={field}
                                        type="password"
                                        placeholder={`Auth passphrase ${keepHint}`.trim()}
                                        value={form.snmp_auth_passphrase ?? ''}
                                        onChange={(e) => set('snmp_auth_passphrase', e.target.value)}
                                    />
                                </div>
                            )}
                            {form.snmp_sec_level === 'authPriv' && (
                                <div className="grid grid-cols-2 gap-2">
                                    <select className={field} value={form.snmp_priv_protocol ?? 'AES'} onChange={(e) => set('snmp_priv_protocol', e.target.value)}>
                                        {['AES', 'DES', 'AES-192', 'AES-256'].map((p) => <option key={p} value={p}>{p}</option>)}
                                    </select>
                                    <input
                                        className={field}
                                        type="password"
                                        placeholder={`Privacy passphrase ${keepHint}`.trim()}
                                        value={form.snmp_priv_passphrase ?? ''}
                                        onChange={(e) => set('snmp_priv_passphrase', e.target.value)}
                                    />
                                </div>
                            )}
                        </>
                    ) : (
                        <input
                            className={field}
                            type="password"
                            placeholder={`SNMP community ${keepHint}`.trim()}
                            value={form.snmp_community ?? ''}
                            onChange={(e) => set('snmp_community', e.target.value)}
                        />
                    )}
                </>
            ) : (
                <>
                    <input
                        className={field}
                        placeholder={`Username ${keepHint}`.trim()}
                        value={form.username ?? ''}
                        onChange={(e) => set('username', e.target.value)}
                    />
                    <input
                        className={field}
                        type="password"
                        placeholder={
                            form.type === 'ssh'
                                ? `Password ${initial ? 'leave blank to keep' : '(or use a key below)'}`.trim()
                                : `Password ${keepHint}`.trim()
                        }
                        value={form.password ?? ''}
                        onChange={(e) => set('password', e.target.value)}
                    />
                    {form.type === 'ssh' && (
                        <>
                            <textarea
                                className={`${field} min-h-24 resize-y font-mono text-xs`}
                                placeholder={`SSH private key (PEM / OpenSSH) ${initial && initial.has_private_key ? 'leave blank to keep' : 'optional'}`.trim()}
                                value={form.private_key ?? ''}
                                onChange={(e) => set('private_key', e.target.value)}
                                spellCheck={false}
                            />
                            <p className="px-1 text-[11px] text-white/35">
                                Provide a password, a private key, or both. The key is stored encrypted and used for
                                key-based SSH to the device.
                            </p>
                        </>
                    )}
                    {form.type === 'routeros' && (
                        <input
                            className={`${field} tabular-nums`}
                            type="number"
                            placeholder="API port (8728)"
                            value={form.api_port ?? ''}
                            onChange={(e) => set('api_port', e.target.value === '' ? null : Number(e.target.value))}
                        />
                    )}
                </>
            )}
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

/**
 * A Laravel validation message across the given fields when the server actually rejected
 * the request (a real HTTP response came back) - else `null`, so the caller can tell
 * "the server said no" apart from "no response reached us" (dropped connection, etc.),
 * where the mutation may well have gone through server-side despite the client erroring.
 */
function validationError(e: unknown, fields: string[]): string | null {
    const response = (e as { response?: { data?: { errors?: Record<string, string[]> } } })?.response;
    if (!response) return null;
    for (const f of fields) {
        if (response.data?.errors?.[f]?.[0]) return response.data.errors[f][0];
    }
    return 'Couldn\'t change the password.';
}

function AccountSection() {
    const { data: me } = useCurrentUser();
    const update = useUpdatePassword();
    const [currentPassword, setCurrentPassword] = useState('');
    const [password, setPassword] = useState('');
    const [confirm, setConfirm] = useState('');
    const [error, setError] = useState<string | null>(null);

    function submit() {
        if (update.isPending) return; // guard a fast double-click while the first request is in flight
        setError(null);
        update.mutate(
            { current_password: currentPassword, password, password_confirmation: confirm },
            {
                onSuccess: () => {
                    setError(null); // clear a stale error left over from an earlier failed attempt
                    setCurrentPassword('');
                    setPassword('');
                    setConfirm('');
                    pushToast({ title: 'Password changed', tone: 'up' });
                },
                onError: (e) => {
                    const message = validationError(e, ['current_password', 'password']);
                    // No response reached us (dropped connection, etc.) - the request may well
                    // have been processed server-side despite that, so don\'t flatly claim failure.
                    setError(message ?? 'Lost the response after sending this - check by logging out and back in with the new password before retrying.');
                },
            },
        );
    }

    // Created by single sign-on: there's no My Mate password - the company account is the login.
    if (me && me.has_password === false) {
        return (
            <section className={card}>
                <div className="flex items-center gap-2">
                    <IdentificationBadge weight="light" className="h-4 w-4 text-white/40" />
                    <div>
                        <h2 className="text-sm font-bold text-white">Signed in with SSO</h2>
                        <p className="text-xs text-white/40">You sign in with your company account, so there's no My Mate password to change. Use "Login with SSO" on the sign-in page.</p>
                    </div>
                </div>
            </section>
        );
    }

    return (
        <section className={card}>
            <div className="mb-4 flex items-center gap-2">
                <LockKey weight="light" className="h-4 w-4 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Change password</h2>
                    <p className="text-xs text-white/40">Updates your own operator login. At least 10 characters, mixed case &amp; a number.</p>
                </div>
            </div>

            <div className="space-y-2.5">
                <input
                    className={field}
                    type="password"
                    autoComplete="current-password"
                    placeholder="Current password"
                    value={currentPassword}
                    onChange={(e) => setCurrentPassword(e.target.value)}
                />
                <input
                    className={field}
                    type="password"
                    autoComplete="new-password"
                    placeholder="New password"
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                />
                <input
                    className={field}
                    type="password"
                    autoComplete="new-password"
                    placeholder="Confirm new password"
                    value={confirm}
                    onChange={(e) => setConfirm(e.target.value)}
                />
                {error && <p className="text-xs text-rose-400/90">{error}</p>}
            </div>

            <div className="mt-4 flex justify-end">
                <button
                    onClick={submit}
                    disabled={update.isPending || !currentPassword || !password || !confirm}
                    className="rounded-full bg-emerald-500 px-5 py-2 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {update.isPending ? 'Saving...' : 'Change password'}
                </button>
            </div>
        </section>
    );
}

function CredentialsSection() {
    const { data: creds } = useCredentials();
    const del = useDeleteCredential();
    const [adding, setAdding] = useState(false);
    const [editing, setEditing] = useState<number | null>(null);
    const [deleting, setDeleting] = useState<Credential | null>(null);

    return (
        <section className={card}>
            <div className="mb-4 flex items-center justify-between">
                <div>
                    <h2 className="text-sm font-bold text-white">Credentials</h2>
                    <p className="text-xs text-white/40">SNMP communities &amp; RouterOS logins - encrypted, never shown.</p>
                </div>
                {!adding && (
                    <button
                        onClick={() => {
                            setAdding(true);
                            setEditing(null);
                        }}
                        className="flex items-center gap-1.5 rounded-full bg-white/[0.04] px-3 py-1.5 text-xs font-medium text-white/70 ring-1 ring-white/10 transition hover:text-white"
                    >
                        <Plus weight="bold" className="h-3.5 w-3.5" /> Add
                    </button>
                )}
            </div>

            {adding && <CredentialForm onDone={() => setAdding(false)} />}

            <div className="mt-3 space-y-2">
                {creds?.map((c) =>
                    editing === c.id ? (
                        <CredentialForm key={c.id} initial={c} onDone={() => setEditing(null)} />
                    ) : (
                        <div key={c.id} className="flex items-center gap-3 rounded-xl bg-white/[0.02] px-3 py-2 ring-1 ring-white/[0.06]">
                            <Key weight="light" className="h-4 w-4 shrink-0 text-white/40" />
                            <span className="min-w-0 flex-1 truncate text-sm text-white/85">
                                {c.name}
                                <span className="text-white/35"> - {c.type === 'snmp' ? 'SNMP' : c.type === 'ssh' ? 'SSH' : 'RouterOS'}</span>
                                {c.device_count > 0 && <span className="text-white/30"> - {c.device_count} device(s)</span>}
                            </span>
                            {!c.has_secret && <span className="text-[10px] text-amber-300/80">no secret</span>}
                            <button onClick={() => { setEditing(c.id); setAdding(false); }} title="Edit" className="rounded-md p-1 text-white/40 hover:bg-white/5 hover:text-white/80">
                                <PencilSimple weight="bold" className="h-3.5 w-3.5" />
                            </button>
                            <button
                                onClick={() => setDeleting(c)}
                                title="Delete"
                                className="rounded-md p-1 text-white/40 hover:bg-rose-500/10 hover:text-rose-300"
                            >
                                <Trash weight="bold" className="h-3.5 w-3.5" />
                            </button>
                        </div>
                    ),
                )}
                {creds && creds.length === 0 && !adding && (
                    <p className="text-xs text-white/40">No credentials yet - add one for SNMP or the RouterOS API.</p>
                )}
            </div>

            {deleting && (
                <ConfirmDialog
                    title="Delete credential"
                    icon={<Trash weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Delete the credential <span className="font-semibold text-white/85">{deleting.name}</span>?
                            {deleting.device_count > 0 && (
                                <> {deleting.device_count} device(s) will lose it.</>
                            )}
                        </>
                    }
                    confirmLabel="Delete"
                    tone="danger"
                    busy={del.isPending}
                    onConfirm={() =>
                        del.mutate(deleting.id, {
                            onSuccess: () => setDeleting(null),
                            onError: () => {
                                pushToast({ title: 'Couldn\'t delete the credential', tone: 'down' });
                                setDeleting(null);
                            },
                        })
                    }
                    onClose={() => setDeleting(null)}
                />
            )}
        </section>
    );
}

/**
 * A strong random operator password. Uses the crypto RNG (never Math.random)
 * and guarantees one lower / upper / digit / symbol so it always clears the server floor
 * (`Password::min(10)->letters()->mixedCase()->numbers()`). Ambiguous glyphs (0/O/1/l/I)
 * are excluded so an admin can read it out loud without confusion.
 */
function generatePassword(length = 16): string {
    const lower = 'abcdefghijkmnpqrstuvwxyz';
    const upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    const digits = '23456789';
    const symbols = '!@#$%^&*-_=+';
    const all = lower + upper + digits + symbols;
    const rand = (max: number) => crypto.getRandomValues(new Uint32Array(1))[0] % max;
    const pick = (set: string) => set[rand(set.length)];

    const chars = [pick(lower), pick(upper), pick(digits), pick(symbols)];
    while (chars.length < length) chars.push(pick(all));
    // Fisher-Yates so the guaranteed-category chars aren\'t always in the first four slots.
    for (let i = chars.length - 1; i > 0; i--) {
        const j = rand(i + 1);
        [chars[i], chars[j]] = [chars[j], chars[i]];
    }
    return chars.join('');
}

/** Per-map access picker (GitHub #28), shared by the operator and group forms. */
function MapChecklist({ value, onChange }: { value: number[]; onChange: (ids: number[]) => void }) {
    const { data: allMaps } = useMaps();
    return (
        <div className="max-h-40 space-y-1 overflow-y-auto rounded-lg bg-black/20 p-2 ring-1 ring-white/10">
            {(allMaps ?? []).length === 0 && <p className="px-1 text-xs text-white/35">No maps yet.</p>}
            {(allMaps ?? []).map((m) => {
                const on = value.includes(m.id);
                return (
                    <label key={m.id} className="flex cursor-pointer items-center gap-2 px-1 py-0.5 text-xs text-white/70">
                        <input
                            type="checkbox"
                            checked={on}
                            onChange={(e) => onChange(e.target.checked ? [...value, m.id] : value.filter((id) => id !== m.id))}
                            className="h-3.5 w-3.5 rounded border-white/20 bg-white/[0.05] text-emerald-500 focus:ring-emerald-400/60"
                        />
                        {m.parent_map_id ? '- ' : ''}{m.name}
                    </label>
                );
            })}
            <p className="px-1 pt-1 text-[10px] text-white/35">Granting a parent map includes its sub-maps.</p>
        </div>
    );
}

/** Features a restricted operator can be let into beyond the maps (App\Support\RestrictedPermissions). */
const RESTRICTED_PERMISSIONS: { key: RestrictedPermission; label: string; hint: string }[] = [
    { key: 'outages', label: 'Outages', hint: 'the Outages and Availability pages, for the devices on their maps' },
];

function PermissionChecklist({ value, onChange, intro }: { value: RestrictedPermission[]; onChange: (keys: RestrictedPermission[]) => void; intro: string }) {
    return (
        <div className="space-y-1 px-1">
            <p className="text-xs text-white/45">{intro}</p>
            {RESTRICTED_PERMISSIONS.map((p) => (
                <label key={p.key} className="flex cursor-pointer items-center gap-2.5 py-0.5 text-sm text-white/70">
                    <input
                        type="checkbox"
                        checked={value.includes(p.key)}
                        onChange={(e) => onChange(e.target.checked ? [...value, p.key] : value.filter((k) => k !== p.key))}
                        className="h-4 w-4 rounded border-white/20 bg-white/[0.05] text-emerald-500 focus:ring-emerald-400/60"
                    />
                    <span>
                        {p.label} <span className="text-xs text-white/40">- {p.hint}</span>
                    </span>
                </label>
            ))}
        </div>
    );
}

function UserForm({ initial, onDone }: { initial?: Operator; onDone: () => void }) {
    const save = useSaveUser();
    const resetPasskeys = useResetPasskeys();
    const [confirmReset, setConfirmReset] = useState(false);
    const [form, setForm] = useState<UserInput>({
        id: initial?.id,
        name: initial?.name ?? '',
        email: initial?.email ?? '',
        is_admin: initial?.is_admin ?? false,
        restricted: initial?.restricted ?? false,
        passkey_exempt: initial?.passkey_exempt ?? false,
        map_ids: initial?.map_ids ?? [],
        group_ids: initial?.group_ids ?? [],
        permissions: initial?.permissions ?? [],
        disabled: initial?.disabled ?? false,
    });
    const { data: me } = useCurrentUser();
    const { data: groups } = useUserGroups(); // UserForm is admin-only, so this is always allowed
    const { data: sso } = useSsoSettings(); // admin-only too
    const [password, setPassword] = useState('');
    // New account for someone who'll sign in with SSO: no password, admin comes from their role.
    const [ssoOnly, setSsoOnly] = useState(false);
    const [showPassword, setShowPassword] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const set = <K extends keyof UserInput>(k: K, v: UserInput[K]) => setForm((f) => ({ ...f, [k]: v }));
    const editing = Boolean(initial);
    const offerSsoOnly = !editing && (sso?.configured ?? false);
    const creatingSsoOnly = offerSsoOnly && ssoOnly;

    function generate() {
        const pw = generatePassword();
        setPassword(pw);
        setShowPassword(true); // reveal so the admin can see/share what was set
        navigator.clipboard
            ?.writeText(pw)
            .then(() => pushToast({ title: 'Password generated & copied', detail: 'Share it with the operator - they can change it later.', tone: 'info' }))
            .catch(() => pushToast({ title: 'Password generated', detail: 'Copy it before saving - it won\'t be shown again.', tone: 'info' }));
    }

    function submit() {
        if (save.isPending) return;
        setError(null);
        save.mutate(
            creatingSsoOnly ? { ...form, is_admin: false, sso_only: true, password: undefined } : { ...form, password: password || undefined },
            {
                onSuccess: () => {
                    pushToast({ title: editing ? 'Operator updated' : 'Operator added', detail: creatingSsoOnly ? 'Their first SSO sign-in with this email links to it.' : undefined, tone: 'up' });
                    onDone();
                },
                onError: (e) => setError(validationError(e, ['name', 'email', 'password', 'sso_only', 'is_admin', 'disabled']) ?? 'Couldn\'t save the operator.'),
            },
        );
    }

    return (
        <div className="space-y-2.5 rounded-xl bg-white/[0.03] p-3 ring-1 ring-white/10">
            <input className={field} placeholder="Name" value={form.name} onChange={(e) => set('name', e.target.value)} />
            <input
                className={field}
                type="email"
                autoComplete="off"
                placeholder="Email"
                value={form.email ?? ''}
                onChange={(e) => set('email', e.target.value)}
            />
            {offerSsoOnly && (
                <label className="flex cursor-pointer items-start gap-2.5 px-1 py-1 text-sm text-white/70">
                    <input
                        type="checkbox"
                        checked={ssoOnly}
                        onChange={(e) => setSsoOnly(e.target.checked)}
                        className="mt-0.5 h-4 w-4 rounded border-white/20 bg-white/[0.05] text-emerald-500 focus:ring-emerald-400/60"
                    />
                    <span>
                        <span className="flex items-center gap-1.5">
                            <IdentificationBadge weight="bold" className="h-3.5 w-3.5 text-sky-300/80" /> SSO only - no password
                        </span>
                        <span className="block text-xs text-white/40">Set them up before they first sign in. The email must match their SSO email exactly.</span>
                    </span>
                </label>
            )}
            {!creatingSsoOnly && (
            <div className="flex items-center gap-2">
                <div className="relative min-w-0 flex-1">
                    <input
                        className={`${field} pr-9`}
                        type={showPassword ? 'text' : 'password'}
                        autoComplete="new-password"
                        placeholder={
                    editing
                        ? initial?.has_password === false ? 'No password - signs in with SSO (set one to allow password sign-in)' : 'New password (leave blank to keep)'
                        : 'Password - 10+ chars, mixed case & a number'
                }
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                    />
                    {password !== '' && (
                        <button
                            type="button"
                            onClick={() => setShowPassword((s) => !s)}
                            title={showPassword ? 'Hide' : 'Show'}
                            className="absolute inset-y-0 right-2 my-auto grid h-6 w-6 place-items-center rounded-md text-white/40 hover:text-white/80"
                        >
                            {showPassword ? <EyeSlash weight="bold" className="h-4 w-4" /> : <Eye weight="bold" className="h-4 w-4" />}
                        </button>
                    )}
                </div>
                <button
                    type="button"
                    onClick={generate}
                    title="Generate a strong random password"
                    className="flex shrink-0 items-center gap-1.5 rounded-xl bg-white/[0.04] px-3 py-2 text-xs font-medium text-white/70 ring-1 ring-white/10 transition hover:text-white"
                >
                    <ArrowsClockwise weight="bold" className="h-3.5 w-3.5" /> Generate
                </button>
            </div>
            )}
            {creatingSsoOnly ? (
                <p className="flex items-start gap-1.5 px-1 text-xs text-white/45">
                    <ShieldCheck weight="bold" className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    Administrator or operator comes from their role at the identity provider when they sign in.
                </p>
            ) : (
            <label className="flex cursor-pointer items-center gap-2.5 px-1 py-1 text-sm text-white/70">
                <input
                    type="checkbox"
                    checked={form.is_admin}
                    onChange={(e) => set('is_admin', e.target.checked)}
                    className="h-4 w-4 rounded border-white/20 bg-white/[0.05] text-emerald-500 focus:ring-emerald-400/60"
                />
                <span className="flex items-center gap-1.5">
                    <ShieldCheck weight="bold" className="h-3.5 w-3.5 text-emerald-300/80" /> Administrator - can manage operator accounts
                </span>
            </label>
            )}
            {initial?.sso && (
                <p className="flex items-start gap-1.5 px-1 text-xs text-white/45">
                    <IdentificationBadge weight="bold" className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    Signs in with SSO. Administrator is set from their role at the identity provider each time they sign in, so a change here only lasts until then.
                </p>
            )}

            {/* Per-map access (GitHub #28). Only meaningful for non-admins; admins see everything. */}
            {(creatingSsoOnly || !form.is_admin) && (
                <>
                    <label className="flex cursor-pointer items-center gap-2.5 px-1 py-1 text-sm text-white/70">
                        <input
                            type="checkbox"
                            checked={form.restricted ?? false}
                            onChange={(e) => set('restricted', e.target.checked)}
                            className="h-4 w-4 rounded border-white/20 bg-white/[0.05] text-emerald-500 focus:ring-emerald-400/60"
                        />
                        <span>Restrict to specific maps - only sees the maps and devices below</span>
                    </label>
                    {form.restricted && <MapChecklist value={form.map_ids ?? []} onChange={(ids) => set('map_ids', ids)} />}
                    <PermissionChecklist
                        value={form.permissions ?? []}
                        onChange={(keys) => set('permissions', keys)}
                        intro="While restricted (here or by a group), also let them use"
                    />
                    {(groups ?? []).length > 0 && (
                        <div className="space-y-1 px-1">
                            <p className="text-xs text-white/45">Groups - their access applies too, the most restrictive wins</p>
                            <div className="flex flex-wrap gap-1.5">
                                {(groups ?? []).map((g) => {
                                    const on = (form.group_ids ?? []).includes(g.id);
                                    return (
                                        <button
                                            key={g.id}
                                            type="button"
                                            onClick={() => set('group_ids', on ? (form.group_ids ?? []).filter((id) => id !== g.id) : [...(form.group_ids ?? []), g.id])}
                                            title={g.restricted ? 'Restricted to the group\'s maps' : 'Read-only, all maps'}
                                            className={`rounded-full px-2.5 py-1 text-xs ring-1 transition ${on ? 'bg-emerald-500/15 text-emerald-200 ring-emerald-400/30' : 'bg-white/[0.03] text-white/55 ring-white/10 hover:text-white/80'}`}
                                        >
                                            {g.name}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    )}
                </>
            )}
            {/* Exclude from a mandatory-passkey rule - for a wallboard/kiosk that can't do WebAuthn. */}
            <label className="flex cursor-pointer items-center gap-2.5 px-1 py-1 text-sm text-white/70">
                <input
                    type="checkbox"
                    checked={form.passkey_exempt ?? false}
                    onChange={(e) => set('passkey_exempt', e.target.checked)}
                    className="h-4 w-4 rounded border-white/20 bg-white/[0.05] text-emerald-500 focus:ring-emerald-400/60"
                />
                <span className="flex items-center gap-1.5">
                    <Fingerprint weight="bold" className="h-3.5 w-3.5 text-white/40" /> Exclude from mandatory passkey (wallboard / kiosk)
                </span>
            </label>
            {/* Switch the account off without deleting it - not your own. */}
            {editing && initial && initial.id !== me?.id && (
                <label className="flex cursor-pointer items-center gap-2.5 px-1 py-1 text-sm text-white/70">
                    <input
                        type="checkbox"
                        checked={form.disabled ?? false}
                        onChange={(e) => set('disabled', e.target.checked)}
                        className="h-4 w-4 rounded border-white/20 bg-white/[0.05] text-rose-500 focus:ring-rose-400/60"
                    />
                    <span>
                        Disabled - can't sign in; sessions end and API keys stop working
                        {initial.disabled_reason === 'sso' && <span className="block text-xs text-white/40">Disabled by SSO: they no longer have a My Mate role at the identity provider.</span>}
                    </span>
                </label>
            )}
            {/* Lost their passkeys: remove them, so the next password sign-in sets up a new one. */}
            {editing && initial && (
                <button
                    type="button"
                    onClick={() => setConfirmReset(true)}
                    className="flex items-center gap-1.5 px-1 text-xs font-medium text-rose-300/80 hover:text-rose-300"
                >
                    <Fingerprint weight="bold" className="h-3.5 w-3.5" /> Reset passkeys (they've lost them)
                </button>
            )}
            {confirmReset && initial && (
                <ConfirmDialog
                    title="Reset passkeys"
                    icon={<Fingerprint weight="light" className="h-5 w-5" />}
                    message={<>Remove every passkey and recovery code <span className="font-semibold text-white/85">{initial.name}</span> has? They'll sign in with their password and set up a new passkey. Only do this once you're sure it's really them asking.</>}
                    confirmLabel="Reset passkeys"
                    tone="danger"
                    busy={resetPasskeys.isPending}
                    onConfirm={() => resetPasskeys.mutate(initial.id, {
                        onSuccess: (n) => { setConfirmReset(false); pushToast({ title: `Removed ${n} passkey(s)`, detail: `${initial.name} can now sign in with their password.`, tone: 'up' }); },
                        onError: () => { setConfirmReset(false); pushToast({ title: 'Couldn\'t reset the passkeys', tone: 'down' }); },
                    })}
                    onClose={() => setConfirmReset(false)}
                />
            )}
            {error && <p className="text-xs text-rose-400/90">{error}</p>}
            <div className="flex items-center justify-end gap-2 pt-1">
                <button onClick={onDone} className="rounded-full px-3 py-1.5 text-sm text-white/55 hover:text-white/90">
                    Cancel
                </button>
                <button
                    onClick={submit}
                    disabled={save.isPending || form.name === '' || (form.email ?? '') === '' || (!editing && !creatingSsoOnly && password === '')}
                    className="rounded-full bg-emerald-500 px-4 py-1.5 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {save.isPending ? 'Saving...' : 'Save'}
                </button>
            </div>
        </div>
    );
}

/**
 * Operator management. Any operator sees the roster; only an admin gets the
 * add/edit/delete controls (and the API enforces it - the buttons are just not shown to
 * non-admins, who also receive a reduced payload with no emails).
 */
function UsersSection() {
    const { data: me } = useCurrentUser();
    const { data: users } = useUsers();
    const del = useDeleteUser();
    const isAdmin = me?.is_admin ?? false;
    const { data: groups } = useUserGroups(isAdmin);
    const groupName = new Map((groups ?? []).map((g) => [g.id, g.name]));
    const [adding, setAdding] = useState(false);
    const [editing, setEditing] = useState<number | null>(null);
    const [deleting, setDeleting] = useState<Operator | null>(null);

    return (
        <section className={card}>
            <div className="mb-4 flex items-center justify-between">
                <div className="flex items-center gap-2">
                    <UsersThree weight="light" className="h-4 w-4 text-white/40" />
                    <div>
                        <h2 className="text-sm font-bold text-white">Operators</h2>
                        <p className="text-xs text-white/40">
                            {isAdmin ? 'Add, edit or remove operator logins. Passwords are never shown.' : 'Only an admin can add or change operators.'}
                        </p>
                    </div>
                </div>
                {isAdmin && !adding && (
                    <button
                        onClick={() => {
                            setAdding(true);
                            setEditing(null);
                        }}
                        className="flex items-center gap-1.5 rounded-full bg-white/[0.04] px-3 py-1.5 text-xs font-medium text-white/70 ring-1 ring-white/10 transition hover:text-white"
                    >
                        <Plus weight="bold" className="h-3.5 w-3.5" /> Add
                    </button>
                )}
            </div>

            {isAdmin && adding && <UserForm onDone={() => setAdding(false)} />}

            <div className="mt-3 space-y-2">
                {users?.map((u) =>
                    isAdmin && editing === u.id ? (
                        <UserForm key={u.id} initial={u} onDone={() => setEditing(null)} />
                    ) : (
                        <div key={u.id} className="flex items-center gap-3 rounded-xl bg-white/[0.02] px-3 py-2 ring-1 ring-white/[0.06]">
                            <span
                                className={`grid h-6 w-6 shrink-0 place-items-center rounded-lg text-[10px] font-bold ${u.is_admin ? 'bg-emerald-500/15 text-emerald-300' : 'bg-white/[0.05] text-white/50'}`}
                            >
                                {u.name.trim().charAt(0).toUpperCase() || '?'}
                            </span>
                            <span className="min-w-0 flex-1 truncate text-sm text-white/85">
                                {u.name}
                                {u.email && <span className="text-white/35"> - {u.email}</span>}
                            </span>
                            {u.is_admin && (
                                <span className="flex shrink-0 items-center gap-1 rounded-full bg-emerald-500/10 px-2 py-0.5 text-[10px] font-semibold text-emerald-300 ring-1 ring-emerald-400/20">
                                    <ShieldCheck weight="bold" className="h-3 w-3" /> Admin
                                </span>
                            )}
                            {u.restricted && (
                                <span className="shrink-0 rounded-full bg-amber-500/10 px-2 py-0.5 text-[10px] font-semibold text-amber-300/90 ring-1 ring-amber-400/20">
                                    Restricted
                                </span>
                            )}
                            {!u.sso && u.has_password === false && (
                                <span title="Set up for single sign-on - not signed in yet" className="shrink-0 rounded-full bg-sky-500/[0.06] px-2 py-0.5 text-[10px] font-semibold text-sky-300/70 ring-1 ring-sky-400/20">
                                    SSO pending
                                </span>
                            )}
                            {u.sso && (
                                <span title={u.sso_last_login_at ? `Last SSO sign-in ${new Date(u.sso_last_login_at).toLocaleString()}` : 'Linked to single sign-on'} className="shrink-0 rounded-full bg-sky-500/10 px-2 py-0.5 text-[10px] font-semibold text-sky-300/90 ring-1 ring-sky-400/20">
                                    SSO
                                </span>
                            )}
                            {u.disabled && (
                                <span title={u.disabled_reason === 'sso' ? 'No My Mate role at the identity provider' : 'Disabled by an administrator'} className="shrink-0 rounded-full bg-rose-500/10 px-2 py-0.5 text-[10px] font-semibold text-rose-300/90 ring-1 ring-rose-400/20">
                                    Disabled
                                </span>
                            )}
                            {(u.group_ids ?? []).map((id) => (
                                <span key={id} className="hidden shrink-0 rounded-full bg-white/[0.04] px-2 py-0.5 text-[10px] text-white/55 ring-1 ring-white/10 sm:inline">
                                    {groupName.get(id) ?? 'Group'}
                                </span>
                            ))}
                            {isAdmin && (
                                <>
                                    <button
                                        onClick={() => {
                                            setEditing(u.id);
                                            setAdding(false);
                                        }}
                                        title="Edit"
                                        className="rounded-md p-1 text-white/40 hover:bg-white/5 hover:text-white/80"
                                    >
                                        <PencilSimple weight="bold" className="h-3.5 w-3.5" />
                                    </button>
                                    {u.id !== me?.id && (
                                        <button
                                            onClick={() => setDeleting(u)}
                                            title="Delete"
                                            className="rounded-md p-1 text-white/40 hover:bg-rose-500/10 hover:text-rose-300"
                                        >
                                            <Trash weight="bold" className="h-3.5 w-3.5" />
                                        </button>
                                    )}
                                </>
                            )}
                        </div>
                    ),
                )}
            </div>

            {deleting && (
                <ConfirmDialog
                    title="Delete operator"
                    icon={<Trash weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Delete the operator <span className="font-semibold text-white/85">{deleting.name}</span>? They will no longer be able to sign in.
                        </>
                    }
                    confirmLabel="Delete"
                    tone="danger"
                    busy={del.isPending}
                    onConfirm={() =>
                        del.mutate(deleting.id, {
                            onSuccess: () => setDeleting(null),
                            onError: (e) => {
                                pushToast({ title: validationError(e, ['user']) ?? 'Couldn\'t delete the operator', tone: 'down' });
                                setDeleting(null);
                            },
                        })
                    }
                    onClose={() => setDeleting(null)}
                />
            )}
        </section>
    );
}

function GroupForm({ initial, onDone }: { initial?: OperatorGroup; onDone: () => void }) {
    const save = useSaveUserGroup();
    const { data: users } = useUsers();
    const [form, setForm] = useState<UserGroupInput>({
        id: initial?.id,
        name: initial?.name ?? '',
        description: initial?.description ?? '',
        restricted: initial?.restricted ?? true,
        permissions: initial?.permissions ?? [],
        map_ids: initial?.map_ids ?? [],
        user_ids: initial?.user_ids ?? [],
    });
    const [error, setError] = useState<string | null>(null);
    const set = <K extends keyof UserGroupInput>(k: K, v: UserGroupInput[K]) => setForm((f) => ({ ...f, [k]: v }));
    // Admins see everything and the server won't take them as members, so don't offer them.
    const candidates = (users ?? []).filter((u) => !u.is_admin);

    function submit() {
        if (save.isPending) return;
        setError(null);
        save.mutate(form, {
            onSuccess: () => {
                pushToast({ title: initial ? 'Group updated' : 'Group added', tone: 'up' });
                onDone();
            },
            onError: (e) => setError(validationError(e, ['name', 'user_ids', 'map_ids']) ?? 'Couldn\'t save the group.'),
        });
    }

    return (
        <div className="space-y-2.5 rounded-xl bg-white/[0.03] p-3 ring-1 ring-white/10">
            <input className={field} placeholder="Name - eg NOC, Field techs - North" value={form.name} onChange={(e) => set('name', e.target.value)} />
            <input
                className={field}
                placeholder="Description (optional)"
                value={form.description ?? ''}
                onChange={(e) => set('description', e.target.value)}
            />
            <div className="flex flex-wrap gap-1.5 px-1">
                {[
                    { restricted: true, label: 'Read-only, only these maps' },
                    { restricted: false, label: 'Read-only, all maps' },
                ].map((o) => (
                    <button
                        key={String(o.restricted)}
                        type="button"
                        onClick={() => set('restricted', o.restricted)}
                        className={`rounded-full px-3 py-1 text-xs ring-1 transition ${form.restricted === o.restricted ? 'bg-emerald-500/15 text-emerald-200 ring-emerald-400/30' : 'bg-white/[0.03] text-white/55 ring-white/10 hover:text-white/80'}`}
                    >
                        {o.label}
                    </button>
                ))}
            </div>
            {form.restricted && <MapChecklist value={form.map_ids} onChange={(ids) => set('map_ids', ids)} />}
            {form.restricted && (
                <PermissionChecklist value={form.permissions} onChange={(keys) => set('permissions', keys)} intro="Also let members use" />
            )}
            <div className="space-y-1 px-1">
                <p className="text-xs text-white/45">Members</p>
                {candidates.length === 0 && <p className="text-xs text-white/35">No non-admin operators yet.</p>}
                <div className="flex flex-wrap gap-1.5">
                    {candidates.map((u) => {
                        const on = form.user_ids.includes(u.id);
                        return (
                            <button
                                key={u.id}
                                type="button"
                                onClick={() => set('user_ids', on ? form.user_ids.filter((id) => id !== u.id) : [...form.user_ids, u.id])}
                                className={`rounded-full px-2.5 py-1 text-xs ring-1 transition ${on ? 'bg-emerald-500/15 text-emerald-200 ring-emerald-400/30' : 'bg-white/[0.03] text-white/55 ring-white/10 hover:text-white/80'}`}
                            >
                                {u.name}
                            </button>
                        );
                    })}
                </div>
            </div>
            {error && <p className="text-xs text-rose-400/90">{error}</p>}
            <div className="flex items-center justify-end gap-2 pt-1">
                <button onClick={onDone} className="rounded-full px-3 py-1.5 text-sm text-white/55 hover:text-white/90">
                    Cancel
                </button>
                <button
                    onClick={submit}
                    disabled={save.isPending || form.name.trim() === ''}
                    className="rounded-full bg-emerald-500 px-4 py-1.5 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                >
                    {save.isPending ? 'Saving...' : 'Save'}
                </button>
            </div>
        </div>
    );
}

/**
 * Operator groups (GitHub #28), admin only. A group carries the access so it's set once for
 * everyone in it. An operator's own restriction still applies, and if any of their groups is
 * restricted they're restricted - the most restrictive setting always wins.
 */
function GroupsSection() {
    const { data: groups } = useUserGroups();
    const del = useDeleteUserGroup();
    const [adding, setAdding] = useState(false);
    const [editing, setEditing] = useState<number | null>(null);
    const [deleting, setDeleting] = useState<OperatorGroup | null>(null);

    return (
        <section className={card}>
            <div className="mb-4 flex items-center justify-between">
                <div className="flex items-center gap-2">
                    <UsersFour weight="light" className="h-4 w-4 text-white/40" />
                    <div>
                        <h2 className="text-sm font-bold text-white">Groups</h2>
                        <p className="text-xs text-white/40">Set map access once and put operators in it. The most restrictive setting wins.</p>
                    </div>
                </div>
                {!adding && (
                    <button
                        onClick={() => {
                            setAdding(true);
                            setEditing(null);
                        }}
                        className="flex items-center gap-1.5 rounded-full bg-white/[0.04] px-3 py-1.5 text-xs font-medium text-white/70 ring-1 ring-white/10 transition hover:text-white"
                    >
                        <Plus weight="bold" className="h-3.5 w-3.5" /> Add
                    </button>
                )}
            </div>

            {adding && <GroupForm onDone={() => setAdding(false)} />}

            <div className="mt-3 space-y-2">
                {groups?.length === 0 && !adding && <p className="px-1 text-xs text-white/35">No groups yet.</p>}
                {groups?.map((g) =>
                    editing === g.id ? (
                        <GroupForm key={g.id} initial={g} onDone={() => setEditing(null)} />
                    ) : (
                        <div key={g.id} className="flex items-center gap-3 rounded-xl bg-white/[0.02] px-3 py-2 ring-1 ring-white/[0.06]">
                            <span className="min-w-0 flex-1 truncate text-sm text-white/85">
                                {g.name}
                                {g.description && <span className="text-white/35"> - {g.description}</span>}
                            </span>
                            <span className="shrink-0 text-[11px] text-white/40">
                                {g.restricted ? `${g.map_ids.length} map${g.map_ids.length === 1 ? '' : 's'}` : 'All maps'}, {g.user_ids.length} member
                                {g.user_ids.length === 1 ? '' : 's'}
                            </span>
                            <button
                                onClick={() => {
                                    setEditing(g.id);
                                    setAdding(false);
                                }}
                                title="Edit"
                                className="rounded-md p-1 text-white/40 hover:bg-white/5 hover:text-white/80"
                            >
                                <PencilSimple weight="bold" className="h-3.5 w-3.5" />
                            </button>
                            <button
                                onClick={() => setDeleting(g)}
                                title="Delete"
                                className="rounded-md p-1 text-white/40 hover:bg-rose-500/10 hover:text-rose-300"
                            >
                                <Trash weight="bold" className="h-3.5 w-3.5" />
                            </button>
                        </div>
                    ),
                )}
            </div>

            {deleting && (
                <ConfirmDialog
                    title="Delete group"
                    icon={<Trash weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Delete the group <span className="font-semibold text-white/85">{deleting.name}</span>? A group that still has operators in it
                            can&apos;t be deleted, move them out first.
                        </>
                    }
                    confirmLabel="Delete"
                    tone="danger"
                    busy={del.isPending}
                    onConfirm={() =>
                        del.mutate(deleting.id, {
                            onSuccess: () => setDeleting(null),
                            onError: (e) => {
                                pushToast({ title: validationError(e, ['group']) ?? 'Couldn\'t delete the group', tone: 'down' });
                                setDeleting(null);
                            },
                        })
                    }
                    onClose={() => setDeleting(null)}
                />
            )}
        </section>
    );
}

const AGENT_STATUS: Record<string, { label: string; dot: string; text: string }> = {
    online: { label: 'Online', dot: 'bg-emerald-400', text: 'text-emerald-300' },
    offline: { label: 'Offline', dot: 'bg-white/30', text: 'text-white/40' },
    enrolled: { label: 'Never connected', dot: 'bg-amber-400', text: 'text-amber-300/90' },
};

/**
 * Remote agents (probes). Enrol an agent -> the token is shown ONCE with the config an
 * operator pastes on the probe host. Admin-only for enrol/delete; any operator sees the
 * roster + live online/offline status.
 */
const UPGRADE_LABEL: Record<AgentUpgrade['status'], { text: string; tone: string }> = {
    queued: { text: 'Upgrade queued', tone: 'text-white/45' },
    sent: { text: 'Upgrade sent', tone: 'text-white/45' },
    downloading: { text: 'Downloading upgrade', tone: 'text-white/45' },
    restarting: { text: 'Restarting into', tone: 'text-white/45' },
    done: { text: 'Upgraded to', tone: 'text-emerald-300/80' },
    failed: { text: 'Upgrade failed', tone: 'text-rose-300/90' },
    rolled_back: { text: 'Rolled back from', tone: 'text-amber-300/90' },
};

/** The agent's last remote upgrade, as the agent itself reported it. */
function AgentUpgradeLine({ upgrade }: { upgrade: AgentUpgrade | null }) {
    if (!upgrade) return null;
    const l = UPGRADE_LABEL[upgrade.status];
    if (!l) return null;
    return (
        <span className={`block truncate text-[11px] ${l.tone}`} title={upgrade.message ?? undefined}>
            {l.text} {upgrade.version ?? ''}
            {upgrade.message && <span className="text-white/35"> - {upgrade.message}</span>}
            {upgrade.at && <span className="text-white/25"> - {relativeTime(upgrade.at)}</span>}
        </span>
    );
}

function AgentsSection() {
    const { data: agents } = useAgents();
    const enrol = useEnrolAgent();
    const del = useDeleteAgent();
    const upgradeAgent = useUpgradeAgent();
    const isAdmin = useIsAdmin();
    const [name, setName] = useState('');
    const [token, setToken] = useState<{ name: string; token: string } | null>(null);
    const [deleting, setDeleting] = useState<{ id: number; name: string; device_count: number } | null>(null);

    function submit() {
        if (enrol.isPending || name.trim() === '') return;
        enrol.mutate(name.trim(), {
            onSuccess: (r) => {
                setToken({ name: name.trim(), token: r.token });
                setName('');
            },
            onError: () => pushToast({ title: 'Couldn\'t enrol the agent', tone: 'down' }),
        });
    }

    return (
        <section className={card}>
            <div className="mb-4 flex items-center justify-between">
                <div className="flex items-center gap-2">
                    <Broadcast weight="light" className="h-4 w-4 text-white/40" />
                    <div>
                        <h2 className="text-sm font-bold text-white">Remote agents</h2>
                        <p className="text-xs text-white/40">Probes that poll a remote network over an outbound tunnel. Assign devices to an agent on the device form.</p>
                    </div>
                </div>
            </div>

            {/* Token shown once, right after enrolment */}
            {token && (
                <div className="mb-3 rounded-xl bg-emerald-500/[0.08] p-3 ring-1 ring-emerald-400/20">
                    <p className="text-xs font-semibold text-white/80">Agent "{token.name}" enrolled - copy its token now (shown once):</p>
                    <div className="mt-2 flex items-center gap-2">
                        <code className="min-w-0 flex-1 truncate rounded-lg bg-black/40 px-2 py-1.5 font-mono text-[11px] text-[#a7f3d0]/90">{token.token}</code>
                        <button
                            onClick={() => {
                                navigator.clipboard?.writeText(token.token);
                                pushToast({ title: 'Token copied', tone: 'info' });
                            }}
                            className="flex shrink-0 items-center gap-1 rounded-lg bg-white/[0.06] px-2 py-1.5 text-xs text-white/70 ring-1 ring-white/10 hover:text-white"
                        >
                            <Copy weight="bold" className="h-3.5 w-3.5" /> Copy
                        </button>
                    </div>
                    <p className="mt-2 text-[11px] leading-relaxed text-white/45">
                        On the probe host: <code className="text-white/60">MYMATE_URL=https://&lt;this-server&gt;</code> and <code className="text-white/60">MYMATE_AGENT_TOKEN=...</code>, then run the agent. See the agent README.
                    </p>
                    <button onClick={() => setToken(null)} className="mt-2 text-xs font-semibold text-emerald-300/90 hover:underline">Done</button>
                </div>
            )}

            {isAdmin && !token && (
                <div className="mb-3 flex items-center gap-2">
                    <input
                        className={field}
                        placeholder="Agent name (e.g. Sydney site)"
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && submit()}
                    />
                    <button
                        onClick={submit}
                        disabled={enrol.isPending || name.trim() === ''}
                        className="flex shrink-0 items-center gap-1.5 rounded-full bg-emerald-500 px-4 py-2 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                    >
                        <Plus weight="bold" className="h-3.5 w-3.5" /> {enrol.isPending ? 'Enrolling...' : 'Enrol'}
                    </button>
                </div>
            )}

            <div className="space-y-2">
                {agents?.map((a) => {
                    const st = AGENT_STATUS[a.status] ?? AGENT_STATUS.offline;
                    return (
                        <div key={a.id} className="flex items-center gap-3 rounded-xl bg-white/[0.02] px-3 py-2 ring-1 ring-white/[0.06]">
                            <span className={`h-2 w-2 shrink-0 rounded-full ${st.dot}`} />
                            <span className="min-w-0 flex-1 truncate text-sm text-white/85">
                                {a.name}
                                <span className={`text-xs ${st.text}`}> - {st.label}</span>
                                {a.latency_ms != null && <span className="text-white/30"> - {formatAgentLatency(a.latency_ms)} ms</span>}
                                {a.platform && <span className="text-white/30"> - {a.platform}</span>}
                                {a.version && (
                                    <span className="text-white/30"> - v{a.version.replace(/^v/, '')}</span>
                                )}
                                {a.outdated && (
                                    <span className="ml-1.5 inline-flex items-center gap-1 rounded-full bg-amber-500/15 px-1.5 py-0.5 align-middle text-[10px] font-medium text-amber-300 ring-1 ring-amber-400/25" title="A newer version is available - update this agent to match the server">
                                        <ArrowsClockwise weight="bold" className="h-2.5 w-2.5" /> update
                                    </span>
                                )}
                                {a.device_count > 0 && <span className="text-white/30"> - {a.device_count} device(s)</span>}
                                <AgentUpgradeLine upgrade={a.upgrade ?? null} />
                            </span>
                            {isAdmin && a.outdated && a.upgrade_target && (
                                <button
                                    onClick={() => upgradeAgent.mutate(a.id, {
                                        onError: (e: unknown) => pushToast({
                                            title: `Couldn't upgrade ${a.name}`,
                                            detail: (e as { response?: { data?: { message?: string } } })?.response?.data?.message,
                                            tone: 'down',
                                        }),
                                    })}
                                    disabled={!a.can_upgrade || upgradeAgent.isPending}
                                    title={a.can_upgrade ? `Upgrade to ${a.upgrade_target}. If the new version doesn't stay connected it rolls back by itself.` : a.upgrade_blocker ?? ''}
                                    className="shrink-0 rounded-full px-2.5 py-1 text-xs font-medium text-amber-200 ring-1 ring-amber-400/25 hover:bg-amber-500/10 disabled:cursor-not-allowed disabled:opacity-40"
                                >
                                    Upgrade
                                </button>
                            )}
                            {isAdmin && (
                                <button
                                    onClick={() => setDeleting({ id: a.id, name: a.name, device_count: a.device_count })}
                                    title="Remove agent"
                                    className="rounded-md p-1 text-white/40 hover:bg-rose-500/10 hover:text-rose-300"
                                >
                                    <Trash weight="bold" className="h-3.5 w-3.5" />
                                </button>
                            )}
                        </div>
                    );
                })}
                {agents && agents.length === 0 && (
                    <p className="text-xs text-white/40">No agents yet{isAdmin ? ' - enrol one above to monitor a remote network.' : '.'}</p>
                )}
            </div>

            {deleting && (
                <ConfirmDialog
                    title="Remove agent"
                    icon={<Trash weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Remove the agent <span className="font-semibold text-white/85">{deleting.name}</span>?
                            {deleting.device_count > 0 && <> Its {deleting.device_count} device(s) will revert to central polling.</>}
                        </>
                    }
                    confirmLabel="Remove"
                    tone="danger"
                    busy={del.isPending}
                    onConfirm={() =>
                        del.mutate(deleting.id, {
                            onSuccess: () => setDeleting(null),
                            onError: () => {
                                pushToast({ title: 'Couldn\'t remove the agent', tone: 'down' });
                                setDeleting(null);
                            },
                        })
                    }
                    onClose={() => setDeleting(null)}
                />
            )}
        </section>
    );
}

/** A short human date, or "never" for a null timestamp (a key that hasn't been used yet). */
function shortDate(iso: string | null): string {
    if (!iso) return 'never';
    return new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
}

/** A short human date, or "never". */
function passkeyDate(iso: string | null): string {
    if (!iso) return 'never';
    return new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
}

/**
 * Passkeys (Account tab). Self-service: register a passkey (a fingerprint/face/security key) for
 * phishing-resistant sign-in, list them, remove them. When an admin makes passkeys mandatory, an
 * operator with none is forced to add one at their next login.
 */
function PasskeysSection() {
    const { data: passkeys } = usePasskeys();
    const { data: me } = useCurrentUser();
    const register = useRegisterPasskey();
    const del = useDeletePasskey();
    const genCodes = useGenerateRecoveryCodes();
    const [codes, setCodes] = useState<string[] | null>(null); // shown once, right after generating
    const codesLeft = me?.passkey_recovery_codes_left ?? 0;
    const [name, setName] = useState('');
    const [deleting, setDeleting] = useState<Passkey | null>(null);
    const supported = passkeysSupported();

    async function add() {
        if (register.isPending) return;
        try {
            await register.mutateAsync(name.trim() || 'Passkey');
            setName('');
            pushToast({ title: 'Passkey added', tone: 'up' });
        } catch (e) {
            const msg = (e as { response?: { data?: { message?: string } }; message?: string });
            pushToast({ title: 'Couldn\'t add the passkey', detail: msg?.response?.data?.message ?? msg?.message, tone: 'down' });
        }
    }

    return (
        <section className={card}>
            <div className="mb-4 flex items-center gap-2">
                <Fingerprint weight="light" className="h-4 w-4 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Passkeys</h2>
                    <p className="text-xs text-white/40">A fingerprint, face or security key for phishing-resistant sign-in. Needs HTTPS.</p>
                </div>
            </div>

            {!supported ? (
                <p className="text-xs text-amber-300/90">This browser can't do passkeys - they need a secure origin (HTTPS) and a recent browser.</p>
            ) : (
                <div className="mb-3 flex items-center gap-2">
                    <input
                        className={field}
                        placeholder="Name this passkey (e.g. MacBook, YubiKey)"
                        value={name}
                        maxLength={60}
                        onChange={(e) => setName(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && add()}
                    />
                    <button
                        onClick={add}
                        disabled={register.isPending}
                        className="flex shrink-0 items-center gap-1.5 rounded-full bg-emerald-500 px-4 py-2 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                    >
                        <Plus weight="bold" className="h-3.5 w-3.5" /> {register.isPending ? 'Waiting...' : 'Add passkey'}
                    </button>
                </div>
            )}

            <div className="space-y-2">
                {passkeys?.map((p) => (
                    <div key={p.id} className="flex items-center gap-3 rounded-xl bg-white/[0.02] px-3 py-2 ring-1 ring-white/[0.06]">
                        <Fingerprint weight="light" className="h-4 w-4 shrink-0 text-white/40" />
                        <span className="min-w-0 flex-1 truncate text-sm text-white/85">
                            {p.name}
                            <span className="text-white/30"> - added {passkeyDate(p.created_at)}</span>
                            <span className="text-white/30"> - last used {passkeyDate(p.last_used_at)}</span>
                        </span>
                        <button onClick={() => setDeleting(p)} title="Remove passkey" className="rounded-md p-1 text-white/40 hover:bg-rose-500/10 hover:text-rose-300">
                            <Trash weight="bold" className="h-3.5 w-3.5" />
                        </button>
                    </div>
                ))}
                {passkeys && passkeys.length === 0 && <p className="text-xs text-white/40">No passkeys yet.</p>}
            </div>

            {/* A way back in if the passkey is lost: a second passkey, and saved recovery codes. */}
            {passkeys && passkeys.length > 0 && (
                <div className="mt-4 space-y-2 border-t border-white/[0.06] pt-4">
                    {passkeys.length === 1 && (
                        <p className="text-xs leading-relaxed text-amber-300/90">
                            You only have one passkey. Add one on a second device too, so losing this one doesn't lock you out.
                        </p>
                    )}
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <p className="text-xs text-white/50">
                            Recovery codes: {codesLeft > 0 ? <span className="text-white/75">{codesLeft} left</span> : <span className="text-amber-300/90">none saved</span>}
                            <span className="text-white/35"> - one-time codes to sign in if you lose your passkeys.</span>
                        </p>
                        <button
                            onClick={() => genCodes.mutate(undefined, {
                                onSuccess: (c) => setCodes(c),
                                onError: () => pushToast({ title: 'Couldn\'t create recovery codes', tone: 'down' }),
                            })}
                            disabled={genCodes.isPending}
                            className="shrink-0 rounded-full px-3 py-1.5 text-xs font-medium text-emerald-200 ring-1 ring-emerald-400/25 hover:bg-emerald-500/10 disabled:opacity-40"
                        >
                            {codesLeft > 0 ? 'Make new codes' : 'Create recovery codes'}
                        </button>
                    </div>
                    {codes && (
                        <div className="rounded-xl bg-amber-500/[0.06] p-3 ring-1 ring-amber-400/25">
                            <p className="text-xs text-amber-200">Save these somewhere safe now (a password manager, or printed). They won't be shown again, and any older codes no longer work.</p>
                            <div className="mt-2 grid grid-cols-2 gap-1 font-mono text-sm text-white/85">
                                {codes.map((c) => <span key={c}>{c}</span>)}
                            </div>
                            <div className="mt-2 flex gap-3">
                                <button onClick={() => { navigator.clipboard?.writeText(codes.join('\n')); pushToast({ title: 'Codes copied', tone: 'up' }); }} className="text-xs font-semibold text-emerald-300/90 hover:underline">Copy</button>
                                <button onClick={() => setCodes(null)} className="text-xs font-semibold text-white/50 hover:underline">I've saved them</button>
                            </div>
                        </div>
                    )}
                </div>
            )}

            {deleting && (
                <ConfirmDialog
                    title="Remove passkey"
                    icon={<Trash weight="light" className="h-5 w-5" />}
                    message={<>Remove <span className="font-semibold text-white/85">{deleting.name}</span>? You won't be able to sign in with it.</>}
                    confirmLabel="Remove"
                    tone="danger"
                    busy={del.isPending}
                    onConfirm={() => del.mutate(deleting.id, {
                        onSuccess: () => setDeleting(null),
                        onError: () => { pushToast({ title: 'Couldn\'t remove the passkey', tone: 'down' }); setDeleting(null); },
                    })}
                    onClose={() => setDeleting(null)}
                />
            )}
        </section>
    );
}

/**
 * Security policy (admin): the mandatory-passkey toggle. Turning it ON warns first - every operator
 * without a passkey (and not exempt) is forced to enrol at their next action, and existing sessions
 * are bounced. Wallboard/kiosk accounts on TVs are the ones to watch (mark them exempt on the
 * operator first); public share-link wallboards use unauthenticated tokens and are unaffected.
 */
/**
 * Single sign-on (Settings > Security, admin). OpenID Connect: Microsoft Entra ID by tenant, or any
 * provider by issuer URL. The client secret is write-only (blank keeps the stored one). Who may sign
 * in, and as what, comes from the provider's role claim (Entra app roles) at every sign-in.
 */
function SsoSection() {
    const { data } = useSsoSettings();
    const update = useUpdateSsoSettings();
    const test = useTestSso();
    const { data: groups } = useUserGroups(); // Settings > Security is admin-only
    const [form, setForm] = useState<SsoSettingsInput | null>(null);
    const [secret, setSecret] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [result, setResult] = useState<SsoTestResult | null>(null);

    // Seed the form once the saved settings load.
    useEffect(() => {
        if (!data || form) return;
        setForm({
            enabled: data.enabled, provider: data.provider, tenant: data.tenant, issuer: data.issuer, client_id: data.client_id,
            role_claim: data.role_claim, admin_role: data.admin_role, operator_role: data.operator_role,
            restrict_new_users: data.restrict_new_users, default_group_ids: data.default_group_ids,
        });
    }, [data, form]);

    if (!data || !form) return <section className={card}><p className="text-xs text-white/40">Loading single sign-on settings...</p></section>;

    const set = <K extends keyof SsoSettingsInput>(k: K, v: SsoSettingsInput[K]) => setForm((f) => (f ? { ...f, [k]: v } : f));
    const entra = form.provider === 'entra';
    const label = 'block px-1 pb-1 text-[11px] font-medium text-white/55';

    function save() {
        if (!form || update.isPending) return;
        setError(null);
        update.mutate(
            { ...form, client_secret: secret === '' ? null : secret },
            {
                onSuccess: () => { setSecret(''); pushToast({ title: 'Single sign-on settings saved', tone: 'up' }); },
                onError: (e) => {
                    const errors = (e as { response?: { data?: { errors?: Record<string, string[]>; message?: string } } }).response?.data;
                    setError(errors?.errors ? Object.values(errors.errors)[0]?.[0] ?? null : errors?.message ?? 'Couldn\'t save the settings.');
                },
            },
        );
    }

    return (
        <section className={card}>
            <div className="mb-4 flex items-center gap-2">
                <IdentificationBadge weight="light" className="h-4 w-4 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Single sign-on</h2>
                    <p className="text-xs text-white/40">Let people sign in with your company account (Microsoft Entra ID or another OpenID Connect provider) instead of a My Mate password.</p>
                </div>
            </div>

            <div className="space-y-3">
                <label className="flex items-center justify-between gap-4">
                    <span className="min-w-0 flex-1 text-sm text-white/70">
                        Show "Login with SSO" on the sign-in page
                        <span className="block text-xs text-white/40">Password sign-in keeps working for accounts that have a password.</span>
                    </span>
                    <Toggle checked={form.enabled} onChange={(v) => set('enabled', v)} />
                </label>

                <div>
                    <span className={label}>Provider</span>
                    <select className={field} value={form.provider} onChange={(e) => set('provider', e.target.value as SsoSettingsInput['provider'])}>
                        <option value="entra">Microsoft Entra ID</option>
                        <option value="oidc">Other OpenID Connect provider</option>
                    </select>
                </div>

                {entra ? (
                    <div>
                        <span className={label}>Directory (tenant) ID</span>
                        <input className={field} value={form.tenant} onChange={(e) => set('tenant', e.target.value)} placeholder="00000000-0000-0000-0000-000000000000 or yourco.onmicrosoft.com" />
                    </div>
                ) : (
                    <div>
                        <span className={label}>Issuer URL</span>
                        <input className={field} value={form.issuer} onChange={(e) => set('issuer', e.target.value)} placeholder="https://id.example.com/application/o/mymate" />
                    </div>
                )}

                <div>
                    <span className={label}>{entra ? 'Application (client) ID' : 'Client ID'}</span>
                    <input className={field} value={form.client_id} onChange={(e) => set('client_id', e.target.value)} autoComplete="off" />
                </div>
                <div>
                    <span className={label}>Client secret {entra ? '' : '(if your provider issued one)'}</span>
                    <input
                        className={field}
                        type="password"
                        autoComplete="new-password"
                        value={secret}
                        onChange={(e) => setSecret(e.target.value)}
                        placeholder={data.client_secret_set ? 'Saved - leave blank to keep it' : 'Paste the secret value'}
                    />
                    {entra && <p className="px-1 pt-1 text-[11px] text-white/35">Entra secrets expire (at most 24 months). Put a reminder in to replace it before then.</p>}
                </div>

                <div>
                    <span className={label}>Redirect URI - register this at the provider</span>
                    <div className="flex items-center gap-2">
                        <input className={`${field} font-mono text-xs`} value={data.callback_url} readOnly onFocus={(e) => e.currentTarget.select()} />
                        <button
                            type="button"
                            onClick={() => navigator.clipboard?.writeText(data.callback_url).then(() => pushToast({ title: 'Redirect URI copied', tone: 'info' }))}
                            title="Copy"
                            className="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-white/[0.04] text-white/60 ring-1 ring-white/10 hover:text-white"
                        >
                            <Copy weight="bold" className="h-4 w-4" />
                        </button>
                    </div>
                    <p className="px-1 pt-1 text-[11px] text-white/35">Built from the address you're using now - open these settings from the address everyone uses (https).</p>
                </div>

                <div className="space-y-2 border-t border-white/5 pt-3">
                    <p className="px-1 text-xs text-white/45">
                        Roles come from the provider at every sign-in. {entra ? 'Create these as app roles on the app registration and assign people or groups to them.' : 'Your provider must put them in the claim below.'} Anyone with neither role can't sign in.
                    </p>
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                        <div>
                            <span className={label}>Administrator role</span>
                            <input className={field} value={form.admin_role} onChange={(e) => set('admin_role', e.target.value)} />
                        </div>
                        <div>
                            <span className={label}>Operator role (read-only)</span>
                            <input className={field} value={form.operator_role} onChange={(e) => set('operator_role', e.target.value)} />
                        </div>
                    </div>
                    {!entra && (
                        <div>
                            <span className={label}>Role claim</span>
                            <input className={field} value={form.role_claim} onChange={(e) => set('role_claim', e.target.value)} placeholder="roles" />
                        </div>
                    )}
                </div>

                {/* Accounts SSO creates itself: nobody set one up with that email (or it was mistyped). */}
                <div className="space-y-2 border-t border-white/5 pt-3">
                    <p className="px-1 text-xs text-white/45">
                        New accounts. When someone signs in with SSO and no account has their email, one is created for them. To give people their maps before they first sign in, add them under Operators as "SSO only" instead.
                    </p>
                    <label className="flex items-center justify-between gap-4">
                        <span className="min-w-0 flex-1 text-sm text-white/70">
                            New users start restricted
                            <span className="block text-xs text-white/40">They see no maps until an administrator grants some, or a default group below does. Administrators are never restricted.</span>
                        </span>
                        <Toggle checked={form.restrict_new_users} onChange={(v) => set('restrict_new_users', v)} />
                    </label>
                    <div className="space-y-1 px-1">
                        <p className="text-xs text-white/45">Default groups for new users{(groups ?? []).length === 0 ? ' - create groups under Operators first' : ''}</p>
                        {(groups ?? []).length > 0 && (
                            <div className="flex flex-wrap gap-1.5">
                                {(groups ?? []).map((g) => {
                                    const on = form.default_group_ids.includes(g.id);
                                    return (
                                        <button
                                            key={g.id}
                                            type="button"
                                            onClick={() => set('default_group_ids', on ? form.default_group_ids.filter((id) => id !== g.id) : [...form.default_group_ids, g.id])}
                                            title={g.restricted ? 'Restricted to the group\'s maps' : 'Read-only, all maps'}
                                            className={`rounded-full px-2.5 py-1 text-xs ring-1 transition ${on ? 'bg-emerald-500/15 text-emerald-200 ring-emerald-400/30' : 'bg-white/[0.03] text-white/55 ring-white/10 hover:text-white/80'}`}
                                        >
                                            {g.name}
                                        </button>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {error && <p className="mt-3 text-xs text-rose-400/90">{error}</p>}
            {result && (
                <p className={`mt-3 text-xs ${result.ok ? 'text-emerald-300/90' : 'text-rose-400/90'}`}>
                    {result.ok ? `Reached ${result.issuer}.` : `Test failed: ${result.message}`}
                </p>
            )}

            <div className="mt-4 flex items-center justify-end gap-2">
                <button
                    type="button"
                    onClick={() => { setResult(null); test.mutate(undefined, { onSuccess: setResult, onError: () => pushToast({ title: 'Couldn\'t run the test', tone: 'down' }) }); }}
                    disabled={test.isPending || !data.configured}
                    title={data.configured ? 'Check the saved settings reach your provider' : 'Save the provider settings first'}
                    className="rounded-lg px-3 py-1.5 text-sm text-white/60 ring-1 ring-white/10 hover:bg-white/5 hover:text-white/85 disabled:opacity-40"
                >
                    {test.isPending ? 'Testing...' : 'Test'}
                </button>
                <button onClick={save} disabled={update.isPending} className="rounded-lg bg-emerald-500 px-4 py-1.5 text-sm font-semibold text-emerald-950 hover:bg-emerald-400 disabled:opacity-40">
                    {update.isPending ? 'Saving...' : 'Save'}
                </button>
            </div>
        </section>
    );
}

function SecuritySection() {
    const { data } = useSecuritySettings();
    const update = useUpdateSecuritySettings();
    const [confirming, setConfirming] = useState(false);
    const required = data?.passkey_required ?? false;

    function apply(next: boolean) {
        update.mutate(next, {
            onSuccess: () => { setConfirming(false); pushToast({ title: next ? 'Passkeys are now required' : 'Passkey requirement off', tone: 'info' }); },
            onError: () => { setConfirming(false); pushToast({ title: 'Couldn\'t change the setting', tone: 'down' }); },
        });
    }

    return (
        <section className={card}>
            <div className="mb-4 flex items-center gap-2">
                <ShieldCheck weight="light" className="h-4 w-4 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Sign-in security</h2>
                    <p className="text-xs text-white/40">Require every operator to use a passkey as a second factor. Needs HTTPS.</p>
                </div>
            </div>

            <label className="flex items-center justify-between gap-4">
                <span className="min-w-0 flex-1 text-sm text-white/70">Require passkeys for all operators</span>
                <Toggle checked={required} disabled={update.isPending} onChange={(next) => (next ? setConfirming(true) : apply(false))} />
            </label>

            {confirming && (
                <ConfirmDialog
                    title="Require passkeys?"
                    icon={<Fingerprint weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Every operator without a passkey{data?.affected_operators ? <> (<span className="font-semibold text-white/85">{data.affected_operators}</span> right now)</> : ''} will be
                            forced to set one up at their next action, and current sessions are signed out.
                            <span className="mt-2 block text-amber-200/90">Watch out for wallboard/kiosk accounts on TVs - they can't tap a passkey. Mark those operators "exclude from mandatory passkey" first. (Public share-link wallboards are unaffected.)</span>
                        </>
                    }
                    confirmLabel="Require passkeys"
                    busy={update.isPending}
                    onConfirm={() => apply(true)}
                    onClose={() => setConfirming(false)}
                />
            )}
        </section>
    );
}

/**
 * The house default look for custom graphs (admin): area fill, stacking, and the series colour
 * palette. Every graph without its own style inherits fill/stacking; the palette is assigned to
 * series in order and wraps when a graph has more series than colours. A series can still pin its
 * own colour in the graph editor.
 */
function GraphDefaultsSection() {
    const { data } = useGraphStyleDefaults();
    const update = useUpdateGraphStyleDefaults();
    const [fill, setFill] = useState(false);
    const [stacked, setStacked] = useState(false);
    const [colorMode, setColorMode] = useState<GraphColorMode>('group');
    const [palette, setPalette] = useState<string[]>([]);

    // Seed the controls once the saved default loads.
    useEffect(() => {
        if (!data) return;
        setFill(data.fill);
        setStacked(data.stacked);
        setColorMode(data.color_mode);
        setPalette(data.palette);
    }, [data]);

    const setColor = (i: number, v: string) => setPalette((p) => p.map((c, j) => (j === i ? v : c)));
    const removeColor = (i: number) => setPalette((p) => p.filter((_, j) => j !== i));
    // A fresh colour continues around the default ramp so a new swatch isn't a duplicate.
    const addColor = () => setPalette((p) => [...p, GRAPH_PALETTE[p.length % GRAPH_PALETTE.length]]);

    function save() {
        if (palette.length === 0) { pushToast({ title: 'Add at least one colour', tone: 'down' }); return; }
        update.mutate({ fill, stacked, color_mode: colorMode, palette }, {
            onSuccess: () => pushToast({ title: 'Graph defaults saved', tone: 'up' }),
            onError: () => pushToast({ title: "Couldn't save graph defaults", tone: 'down' }),
        });
    }

    return (
        <section className={card}>
            <div className="mb-4 flex items-center gap-2">
                <ChartLine weight="light" className="h-4 w-4 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Graph defaults</h2>
                    <p className="text-xs text-white/40">The default look for custom graphs. Each graph can override this in its editor.</p>
                </div>
            </div>

            <div className="space-y-3">
                <label className="flex items-center justify-between gap-4">
                    <span className="min-w-0 flex-1 text-sm text-white/70">Stack series<span className="block text-xs text-white/40">Same-scale series pile up to their combined total.</span></span>
                    <Toggle checked={stacked} onChange={setStacked} />
                </label>
                <label className="flex items-center justify-between gap-4">
                    <span className="min-w-0 flex-1 text-sm text-white/70">Fill under lines<span className="block text-xs text-white/40">Shade the area beneath each series{stacked ? ' (always on when stacked)' : ''}.</span></span>
                    <Toggle checked={fill || stacked} disabled={stacked} onChange={setFill} />
                </label>

                <label className="flex items-center justify-between gap-4">
                    <span className="min-w-0 flex-1 text-sm text-white/70">Colour mode<span className="block text-xs text-white/40">Shared: an interface's in + out share a colour (out dashed). Distinct: every series its own colour.</span></span>
                    <select
                        value={colorMode}
                        onChange={(e) => setColorMode(e.target.value as GraphColorMode)}
                        className="w-48 shrink-0 rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white outline-none ring-1 ring-white/10 [color-scheme:dark] focus:ring-2 focus:ring-emerald-400/60"
                    >
                        <option value="group">Shared per interface</option>
                        <option value="series">Distinct per series</option>
                    </select>
                </label>

                <div className="border-t border-white/5 pt-3">
                    <p className="text-sm text-white/70">Series colours<span className="block text-xs text-white/40">Assigned to series in order. Add as many as you like; graphs with more series than colours wrap around.</span></p>
                    <div className="mt-2.5 flex flex-wrap items-center gap-2">
                        {palette.map((c, i) => (
                            <div key={i} className="group relative">
                                <label className="block cursor-pointer" title={`Colour ${i + 1}`}>
                                    <span className="block h-8 w-8 rounded-lg ring-1 ring-white/15" style={{ backgroundColor: c }} />
                                    <input type="color" value={c} onChange={(e) => setColor(i, e.target.value)} className="absolute inset-0 h-full w-full cursor-pointer opacity-0" aria-label={`Colour ${i + 1}`} />
                                </label>
                                {palette.length > 1 && (
                                    <button onClick={() => removeColor(i)} title="Remove colour" className="absolute -right-1.5 -top-1.5 hidden h-4 w-4 place-items-center rounded-full bg-surface text-white/60 ring-1 ring-white/20 hover:text-rose-300 group-hover:grid">
                                        <X weight="bold" className="h-2.5 w-2.5" />
                                    </button>
                                )}
                            </div>
                        ))}
                        <button onClick={addColor} title="Add colour" className="grid h-8 w-8 place-items-center rounded-lg text-white/40 ring-1 ring-dashed ring-white/25 hover:text-white/70 hover:ring-white/45">
                            <Plus weight="bold" className="h-4 w-4" />
                        </button>
                    </div>
                </div>
            </div>

            <div className="mt-4 flex justify-end">
                <button onClick={save} disabled={update.isPending} className="rounded-lg bg-emerald-500 px-4 py-1.5 text-sm font-semibold text-emerald-950 hover:bg-emerald-400 disabled:opacity-40">Save defaults</button>
            </div>
        </section>
    );
}

/**
 * The map's dot grid (Theme tab). Per-browser preferences, like the link toggles on the map
 * toolbar, so they apply as you change them - no save. The size is also the snap grid, so the
 * dots always mark where a dragged card lands. One colour per theme: a grey that reads on the
 * dark canvas vanishes on the light one and vice versa.
 */
function MapGridSection() {
    const on = useMapGrid();
    const size = useMapGridSize();
    const dark = useMapGridColor('dark');
    const light = useMapGridColor('light');
    // Typed text is kept as-is until blur/Enter, so clearing the box to type "24" doesn't snap to the minimum mid-edit.
    const [sizeText, setSizeText] = useState(String(size));
    useEffect(() => setSizeText(String(size)), [size]);
    const commitSize = () => {
        const v = clampGridSize(Number(sizeText));
        setMapGridSize(v);
        setSizeText(String(v)); // shows the clamped value even when the store didn't change
    };
    const isDefault = size === MAP_GRID_DEFAULT_SIZE && dark === MAP_GRID_DEFAULT_COLOR.dark && light === MAP_GRID_DEFAULT_COLOR.light;

    const swatch = (label: string, value: string, theme: 'dark' | 'light', canvas: string) => (
        <label className="flex items-center justify-between gap-4">
            <span className="min-w-0 flex-1 text-sm text-white/70">{label}</span>
            <span className="relative block cursor-pointer" title={`${label}: ${value}`}>
                {/* Swatch drawn on that theme's canvas colour, so you see the dot as it will look. */}
                <span className="grid h-8 w-14 place-items-center rounded-lg ring-1 ring-white/15" style={{ backgroundColor: canvas }}>
                    <span className="block h-2.5 w-2.5 rounded-full" style={{ backgroundColor: value }} />
                </span>
                <input type="color" value={value} onChange={(e) => setMapGridColor(theme, e.target.value)} className="absolute inset-0 h-full w-full cursor-pointer opacity-0" aria-label={label} />
            </span>
        </label>
    );

    return (
        <section className={card}>
            <div className="mb-4 flex items-center gap-2">
                <DotsNine weight="light" className="h-4 w-4 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Map grid</h2>
                    <p className="text-xs text-white/40">The dot grid on the map, toggled from the map toolbar. Saved in this browser.</p>
                </div>
            </div>

            <div className="space-y-3">
                <label className="flex items-center justify-between gap-4">
                    <span className="min-w-0 flex-1 text-sm text-white/70">Show dot grid</span>
                    <Toggle checked={on} onChange={setMapGrid} />
                </label>
                <label className="flex items-center justify-between gap-4">
                    <span className="min-w-0 flex-1 text-sm text-white/70">
                        Grid size (px)
                        <span className="block text-xs text-white/40">Spacing between dots. Also the snap grid that cards land on when dragged ({MAP_GRID_MIN}-{MAP_GRID_MAX}).</span>
                    </span>
                    <input
                        type="number"
                        min={MAP_GRID_MIN}
                        max={MAP_GRID_MAX}
                        step={1}
                        value={sizeText}
                        onChange={(e) => setSizeText(e.target.value)}
                        onBlur={commitSize}
                        onKeyDown={(e) => e.key === 'Enter' && commitSize()}
                        className={numField}
                    />
                </label>
                <div className="space-y-3 border-t border-white/5 pt-3">
                    {swatch('Dot colour - dark theme', dark, 'dark', '#060608')}
                    {swatch('Dot colour - light theme', light, 'light', '#f4f4f5')}
                </div>
            </div>

            <div className="mt-4 flex justify-end">
                <button
                    onClick={() => {
                        setMapGridSize(MAP_GRID_DEFAULT_SIZE);
                        setMapGridColor('dark', MAP_GRID_DEFAULT_COLOR.dark);
                        setMapGridColor('light', MAP_GRID_DEFAULT_COLOR.light);
                    }}
                    disabled={isDefault}
                    className="rounded-lg px-3 py-1.5 text-sm text-white/60 ring-1 ring-white/10 hover:bg-white/5 hover:text-white/85 disabled:opacity-40"
                >
                    Reset to defaults
                </button>
            </div>
        </section>
    );
}

/**
 * Personal API keys. An operator mints a bearer token for scripts / integrations; the
 * plaintext is shown ONCE right after creation (same pattern as agent enrolment). The key
 * carries the owner's exact access, so a read-only operator's key stays read-only. Self-service:
 * every operator manages their own keys, admin or not.
 */
function ApiKeysSection() {
    const { data: tokens } = useApiTokens();
    const create = useCreateApiToken();
    const del = useDeleteApiToken();
    const [name, setName] = useState('');
    const [minted, setMinted] = useState<{ name: string; token: string } | null>(null);
    const [deleting, setDeleting] = useState<ApiToken | null>(null);

    function submit() {
        if (create.isPending || name.trim() === '') return;
        create.mutate(name.trim(), {
            onSuccess: (r) => {
                setMinted({ name: r.name, token: r.token });
                setName('');
            },
            onError: () => pushToast({ title: 'Couldn\'t create the key', tone: 'down' }),
        });
    }

    return (
        <section className={card}>
            <div className="mb-4 flex items-center gap-2">
                <Terminal weight="light" className="h-4 w-4 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">API keys</h2>
                    <p className="text-xs text-white/40">Personal bearer tokens for scripts &amp; integrations. A key has your exact access - so a read-only login makes read-only keys.</p>
                </div>
            </div>

            {/* Plaintext shown once, right after creation */}
            {minted && (
                <div className="mb-3 rounded-xl bg-emerald-500/[0.08] p-3 ring-1 ring-emerald-400/20">
                    <p className="text-xs font-semibold text-white/80">Key "{minted.name}" created - copy it now (shown once):</p>
                    <div className="mt-2 flex items-center gap-2">
                        <code className="min-w-0 flex-1 truncate rounded-lg bg-black/40 px-2 py-1.5 font-mono text-[11px] text-[#a7f3d0]/90">{minted.token}</code>
                        <button
                            onClick={() => {
                                navigator.clipboard?.writeText(minted.token);
                                pushToast({ title: 'Key copied', tone: 'info' });
                            }}
                            className="flex shrink-0 items-center gap-1 rounded-lg bg-white/[0.06] px-2 py-1.5 text-xs text-white/70 ring-1 ring-white/10 hover:text-white"
                        >
                            <Copy weight="bold" className="h-3.5 w-3.5" /> Copy
                        </button>
                    </div>
                    <p className="mt-2 text-[11px] leading-relaxed text-white/45">
                        Send it as <code className="text-white/60">Authorization: Bearer &lt;key&gt;</code> to the <code className="text-white/60">/api</code> endpoints.
                    </p>
                    <button onClick={() => setMinted(null)} className="mt-2 text-xs font-semibold text-emerald-300/90 hover:underline">Done</button>
                </div>
            )}

            {!minted && (
                <div className="mb-3 flex items-center gap-2">
                    <input
                        className={field}
                        placeholder="Key name (e.g. Grafana, backup script)"
                        value={name}
                        maxLength={60}
                        onChange={(e) => setName(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && submit()}
                    />
                    <button
                        onClick={submit}
                        disabled={create.isPending || name.trim() === ''}
                        className="flex shrink-0 items-center gap-1.5 rounded-full bg-emerald-500 px-4 py-2 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                    >
                        <Plus weight="bold" className="h-3.5 w-3.5" /> {create.isPending ? 'Creating...' : 'Create'}
                    </button>
                </div>
            )}

            <div className="space-y-2">
                {tokens?.map((t) => (
                    <div key={t.id} className="flex items-center gap-3 rounded-xl bg-white/[0.02] px-3 py-2 ring-1 ring-white/[0.06]">
                        <Key weight="light" className="h-4 w-4 shrink-0 text-white/40" />
                        <span className="min-w-0 flex-1 truncate text-sm text-white/85">
                            {t.name}
                            <span className="text-white/30"> - added {shortDate(t.created_at)}</span>
                            <span className="text-white/30"> - last used {shortDate(t.last_used_at)}</span>
                        </span>
                        <button
                            onClick={() => setDeleting(t)}
                            title="Revoke key"
                            className="rounded-md p-1 text-white/40 hover:bg-rose-500/10 hover:text-rose-300"
                        >
                            <Trash weight="bold" className="h-3.5 w-3.5" />
                        </button>
                    </div>
                ))}
                {tokens && tokens.length === 0 && !minted && (
                    <p className="text-xs text-white/40">No API keys yet - create one to script against My Mate.</p>
                )}
            </div>

            {deleting && (
                <ConfirmDialog
                    title="Revoke API key"
                    icon={<Trash weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Revoke the key <span className="font-semibold text-white/85">{deleting.name}</span>? Anything using it will stop working immediately.
                        </>
                    }
                    confirmLabel="Revoke"
                    tone="danger"
                    busy={del.isPending}
                    onConfirm={() =>
                        del.mutate(deleting.id, {
                            onSuccess: () => setDeleting(null),
                            onError: () => {
                                pushToast({ title: 'Couldn\'t revoke the key', tone: 'down' });
                                setDeleting(null);
                            },
                        })
                    }
                    onClose={() => setDeleting(null)}
                />
            )}
        </section>
    );
}

/** Version + whether a newer release is available. */
const STATUS_DOT: Record<StatusLevel, string> = {
    ok: 'bg-emerald-400',
    warn: 'bg-amber-400',
    down: 'bg-rose-400',
};

function SystemStatusSection() {
    const { data, isLoading, refetch, isFetching } = useSystemStatus();

    return (
        <div className="min-w-0 space-y-2.5 rounded-xl bg-white/[0.03] p-3 ring-1 ring-white/10">
            <div className="flex items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                    <ShieldCheck weight="light" className="h-4 w-4 text-white/50" />
                    <h2 className="text-sm font-bold text-white">System status</h2>
                </div>
                <button
                    onClick={() => refetch()}
                    disabled={isFetching}
                    className="rounded-md p-1 text-white/40 transition hover:bg-white/5 hover:text-white/70 disabled:opacity-40"
                    title="Refresh"
                >
                    <ArrowsClockwise weight="bold" className={`h-3.5 w-3.5 ${isFetching ? 'animate-spin' : ''}`} />
                </button>
            </div>
            {isLoading || !data ? (
                <p className="text-xs text-white/40">Checking...</p>
            ) : (
                <ul className="space-y-1.5">
                    {data.map((c) => (
                        <li key={c.key} className="flex items-start justify-between gap-3 text-xs">
                            <span className="flex shrink-0 items-center gap-2 text-white/70">
                                <span className={`h-2 w-2 shrink-0 rounded-full ${STATUS_DOT[c.status]}`} />
                                {c.label}
                            </span>
                            <span className="text-right text-white/40 [overflow-wrap:anywhere]">{c.detail}</span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

const UPGRADE_STEPS: { label: string; cmd: string }[] = [
    { label: 'Debian / Ubuntu package', cmd: 'sudo apt install ./mymate_<version>_amd64.deb' },
    { label: 'Docker Compose', cmd: 'docker compose pull && docker compose up -d' },
    { label: 'Proxmox LXC', cmd: 'Update the package inside the container (see the .deb step), or import the new template.' },
];

function AboutSection() {
    const { data: u, isLoading } = useUpdateCheck();
    const [showUpgrade, setShowUpgrade] = useState(false);

    return (
        <div className="min-w-0 space-y-2.5 rounded-xl bg-white/[0.03] p-3 ring-1 ring-white/10">
            <div className="flex items-center gap-2">
                <Info weight="light" className="h-4 w-4 text-white/50" />
                <h2 className="text-sm font-bold text-white">About</h2>
            </div>
            {isLoading || !u ? (
                <p className="text-xs text-white/40">Checking for updates...</p>
            ) : (
                <div className="space-y-2 text-xs">
                    <div className="flex items-center justify-between">
                        <span className="text-white/45">Version</span>
                        <span className="font-mono text-white/85">{u.current === 'dev' ? 'dev build' : `v${u.current}`}</span>
                    </div>
                    {u.update_available ? (
                        <div className="space-y-2 rounded-lg bg-amber-500/10 p-3 ring-1 ring-amber-400/25">
                            <div className="flex items-center gap-1.5 font-semibold text-amber-300">
                                <CloudArrowDown weight="bold" className="h-3.5 w-3.5" />
                                Update available - {u.latest}
                            </div>
                            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <a
                                    href={u.url ?? '#'}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex items-center gap-1 text-amber-200/90 underline-offset-2 hover:underline"
                                >
                                    Release notes <ArrowRight weight="bold" className="h-3 w-3" />
                                </a>
                                <button
                                    onClick={() => setShowUpgrade((s) => !s)}
                                    className="text-amber-200/70 underline-offset-2 hover:underline"
                                >
                                    {showUpgrade ? 'Hide upgrade steps' : 'How to upgrade'}
                                </button>
                            </div>
                            {showUpgrade && (
                                <div className="space-y-2 border-t border-amber-400/15 pt-2">
                                    {UPGRADE_STEPS.map((s) => (
                                        <div key={s.label}>
                                            <div className="text-[11px] font-medium text-amber-200/70">{s.label}</div>
                                            <code className="mt-0.5 block rounded bg-black/30 px-2 py-1 font-mono text-[11px] text-amber-100/90 [overflow-wrap:anywhere]">
                                                {s.cmd}
                                            </code>
                                        </div>
                                    ))}
                                    <p className="text-[11px] text-amber-200/50">
                                        Grab the new package from the release page, then run the step for how you
                                        installed. Your data and config are kept across upgrades.
                                    </p>
                                </div>
                            )}
                        </div>
                    ) : u.latest ? (
                        <p className="flex items-center gap-1.5 text-emerald-300/80">
                            <Check weight="bold" className="h-3.5 w-3.5" /> You're on the latest release.
                        </p>
                    ) : (
                        <p className="text-white/35">Couldn't reach GitHub to check for updates.</p>
                    )}
                </div>
            )}
        </div>
    );
}

function DangerZoneSection() {
    const reset = useFactoryReset();
    const [open, setOpen] = useState(false);
    const [password, setPassword] = useState('');
    const [confirmText, setConfirmText] = useState('');
    const ready = password.length > 0 && confirmText.trim().toUpperCase() === 'RESET' && !reset.isPending;

    function run() {
        reset.mutate(password, {
            onSuccess: (r) => {
                pushToast({ title: 'Factory reset complete', detail: r.message, tone: 'info' });
                setOpen(false);
                setPassword('');
                setConfirmText('');
            },
            onError: (e: unknown) => {
                const msg = (e as { response?: { data?: { errors?: { password?: string[] }; message?: string } } })?.response?.data;
                pushToast({ title: 'Reset failed', detail: msg?.errors?.password?.[0] ?? msg?.message ?? 'Check your password.', tone: 'down' });
            },
        });
    }

    return (
        <section className={`${card} ring-rose-500/20`}>
            <div className="mb-3 flex items-center gap-2">
                <span className="grid h-8 w-8 place-items-center rounded-lg bg-rose-500/15 text-rose-300 ring-1 ring-rose-400/25">
                    <Trash weight="light" className="h-4 w-4" />
                </span>
                <div>
                    <h2 className="text-sm font-bold text-white">Danger zone</h2>
                    <p className="text-[11px] text-white/40">Irreversible actions</p>
                </div>
            </div>

            <p className="text-xs leading-relaxed text-white/55">
                Factory reset permanently deletes every device, interface, link, map, credential,
                agent, sensor, alert rule and all history - returning My Mate to a clean install.
                Only admin accounts are kept; operator accounts are removed.
            </p>

            {!open ? (
                <button
                    onClick={() => setOpen(true)}
                    className="mt-3 rounded-xl bg-rose-500/10 px-3 py-2 text-xs font-semibold text-rose-300 ring-1 ring-rose-400/25 transition hover:bg-rose-500/20"
                >
                    Factory reset...
                </button>
            ) : (
                <div className="mt-3 space-y-2.5 rounded-xl bg-rose-500/[0.04] p-3 ring-1 ring-rose-400/15">
                    <input
                        type="password"
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                        placeholder="Confirm your password"
                        className={field}
                    />
                    <input
                        value={confirmText}
                        onChange={(e) => setConfirmText(e.target.value)}
                        placeholder='Type RESET to confirm'
                        className={field}
                    />
                    <div className="flex items-center justify-end gap-2">
                        <button
                            onClick={() => { setOpen(false); setPassword(''); setConfirmText(''); }}
                            className="rounded-full px-3 py-1.5 text-xs font-medium text-white/60 transition hover:text-white/90"
                        >
                            Cancel
                        </button>
                        <button
                            onClick={run}
                            disabled={!ready}
                            className="rounded-full bg-rose-500 px-4 py-1.5 text-xs font-semibold text-white shadow-[0_8px_24px_-8px_rgba(244,63,94,0.6)] transition hover:bg-rose-400 disabled:opacity-40"
                        >
                            {reset.isPending ? 'Resetting...' : 'Wipe everything'}
                        </button>
                    </div>
                </div>
            )}
        </section>
    );
}

// A pair of cards side-by-side on wide screens, stacked below lg. items-start keeps
// each card at its natural height rather than stretching to the tallest in the row.
function TwoCol({ children }: { children: React.ReactNode }) {
    return <div className="grid min-w-0 grid-cols-1 items-start gap-6 lg:grid-cols-2">{children}</div>;
}

interface Tab {
    id: string;
    label: string;
    icon: typeof GearSix;
    adminOnly?: boolean;
    render: (isAdmin: boolean) => React.ReactNode;
}

// The settings used to stack into one long scroll; now each concern is a tab so the page
// stays shallow as we add more. Admin-only tabs are hidden from read-only operators, who
// keep just their account, the rosters and the API keys.
const TABS: Tab[] = [
    { id: 'account', label: 'Account', icon: LockKey, render: () => <TwoCol><AccountSection /><PasskeysSection /><ApiKeysSection /></TwoCol> },
    { id: 'security', label: 'Security', icon: ShieldCheck, adminOnly: true, render: () => <TwoCol><SecuritySection /><SsoSection /><WallEmbedSection /></TwoCol> },
    { id: 'engine', label: 'Engine', icon: GearSix, adminOnly: true, render: () => <TwoCol><EngineSettings /><PollingLoadSection /></TwoCol> },
    { id: 'mail', label: 'Mail', icon: Envelope, adminOnly: true, render: () => <MailServerSection /> },
    { id: 'backups', label: 'Backups', icon: FloppyDisk, adminOnly: true, render: () => <BackupEngineSection /> },
    { id: 'cmr', label: 'CMR', icon: PlugsConnected, adminOnly: true, render: () => <CmrControllerSection /> },
    { id: 'credentials', label: 'Credentials', icon: Key, adminOnly: true, render: () => <CredentialsSection /> },
    { id: 'sensors', label: 'Sensors', icon: Gauge, adminOnly: true, render: () => <SensorsSection /> },
    { id: 'graphs', label: 'Graphs', icon: ChartLine, adminOnly: true, render: () => <GraphDefaultsSection /> },
    { id: 'geomap', label: 'Geo map', icon: GlobeHemisphereWest, adminOnly: true, render: () => <TwoCol><EngineSettings section="geomap" /><PausedDevicesSection /></TwoCol> },
    { id: 'sites', label: 'Sites', icon: Buildings, adminOnly: true, render: () => <SiteKindsSection /> },
    // Per-browser look-and-feel - every operator gets it, read-only included.
    { id: 'sounds', label: 'Sounds', icon: SpeakerHigh, render: () => <SoundsSection /> },
    { id: 'theme', label: 'Theme', icon: Palette, render: () => <TwoCol><MapGridSection /></TwoCol> },
    {
        id: 'operators',
        label: 'Operators',
        icon: UsersThree,
        render: (isAdmin) => (
            <div className="space-y-6">
                <UsersSection />
                {isAdmin && <GroupsSection />}
            </div>
        ),
    },
    { id: 'agents', label: 'Agents', icon: Broadcast, render: () => <AgentsSection /> },
    {
        id: 'system',
        label: 'System',
        icon: Info,
        render: (isAdmin) => (
            <div className="space-y-6">
                <TwoCol>
                    <AboutSection />
                    {isAdmin && <SystemStatusSection />}
                </TwoCol>
                {isAdmin && <DangerZoneSection />}
            </div>
        ),
    },
];

function tabFromUrl(): string | null {
    try {
        return new URLSearchParams(window.location.search).get('tab');
    } catch {
        return null;
    }
}

export function SettingsView() {
    // Engine cadence, mail server and credentials are admin-only config.
    // A read-only operator keeps just self-service (change own password), the rosters and API keys.
    const isAdmin = useIsAdmin();
    const tabs = TABS.filter((t) => isAdmin || !t.adminOnly);
    // A link can open a given tab (?tab=sounds, from the speaker button), now or while already here.
    const [active, setActive] = useState(() => tabFromUrl() ?? tabs[0].id);
    useEffect(() => {
        const onNavigate = () => {
            const t = tabFromUrl();
            if (t) setActive(t);
        };
        window.addEventListener(NAVIGATE_EVENT, onNavigate);
        return () => window.removeEventListener(NAVIGATE_EVENT, onNavigate);
    }, []);
    // If the visible set changes (admin flag resolves late) and the active tab vanished, fall back.
    const current = tabs.find((t) => t.id === active) ?? tabs[0];

    return (
        <div className="h-full overflow-y-auto p-6 lg:p-8">
            <div className="animate-rise mx-auto max-w-6xl space-y-6">
                <header className="flex items-center gap-3">
                    <span className="grid h-9 w-9 place-items-center rounded-xl bg-emerald-500/15 text-emerald-300 ring-1 ring-emerald-400/20">
                        <GearSix weight="light" className="h-5 w-5" />
                    </span>
                    <div>
                        <h1 className="text-base font-bold tracking-tight text-white">Settings</h1>
                        <p className="text-xs text-white/40">
                            {isAdmin ? 'Engine cadence, retention & credentials' : 'Your account'}
                        </p>
                    </div>
                </header>

                {/* Tab rail - horizontal, scrolls sideways on narrow screens rather than wrapping
                    into the content. The active tab gets an emerald underline. */}
                <div className="-mx-1 flex gap-1 overflow-x-auto border-b border-white/[0.06] px-1">
                    {tabs.map((t) => {
                        const on = t.id === current.id;
                        return (
                            <button
                                key={t.id}
                                onClick={() => {
                                    setActive(t.id);
                                    // Keep the address in step, so a reload (or a copied link) lands on this tab.
                                    try {
                                        window.history.replaceState(window.history.state, '', `${window.location.pathname}?tab=${t.id}`);
                                    } catch {
                                        /* no history API: the tab still switches */
                                    }
                                }}
                                className={`flex shrink-0 items-center gap-1.5 border-b-2 px-3 py-2.5 text-sm font-medium transition ${
                                    on
                                        ? 'border-emerald-400 text-white'
                                        : 'border-transparent text-white/45 hover:text-white/75'
                                }`}
                            >
                                <t.icon weight={on ? 'fill' : 'light'} className="h-4 w-4" />
                                {t.label}
                            </button>
                        );
                    })}
                </div>

                <div className="min-w-0">{current.render(isAdmin)}</div>
            </div>
        </div>
    );
}
