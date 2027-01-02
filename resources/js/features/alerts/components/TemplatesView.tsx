import { useEffect, useMemo, useRef, useState, type FocusEvent } from 'react';
import { CheckCircle, Copy, LockSimple, Plus, Trash, Warning, X } from '@phosphor-icons/react';
import { ConfirmDialog } from '../../../components/Dialog';
import { DevicePicker, type PickedDevice } from '../../../components/DevicePicker';
import { ALERT_CONDITIONS } from '../../../lib/alertConditions';
import { validationMessage } from '../../../lib/apiClient';
import { pushToast } from '../../../lib/toast';
import type { AlertConditionType, AlertTemplate, AlertTemplateContent, AlertTemplatePart, MessageFormat } from '../../../types';
import {
    useAlertMessageSettings,
    useAlertTemplates,
    useDeleteAlertTemplate,
    useSaveAlertMessageSettings,
    useSaveAlertTemplate,
    useTemplatePreview,
} from '../api/alertTemplates';

const card = 'rounded-2xl bg-white/[0.02] p-4 ring-1 ring-white/[0.06]';
const field =
    'w-full rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none ' +
    'transition duration-300 ease-fluid focus:bg-white/[0.05] focus:ring-2 focus:ring-emerald-400/60';
const code = `${field} font-mono text-[12.5px] leading-relaxed`;
const pill = (on: boolean) =>
    `rounded-full px-3 py-1 text-xs ring-1 transition-colors ${
        on ? 'bg-emerald-500/15 font-semibold text-emerald-200 ring-emerald-400/35' : 'text-white/65 ring-white/10 hover:text-white'
    }`;

type VersionKey = 'general' | AlertConditionType;
type Which = 'alert' | 'recovery';
type FieldName = keyof AlertTemplatePart;

const SHORT_LIMIT = 160;
const conditionLabel = (k: VersionKey) => (k === 'general' ? 'General' : ALERT_CONDITIONS.find((c) => c.value === k)?.label ?? k);
const emptyPart = (): AlertTemplatePart => ({ subject: '', body: '', short: '' });

const PREVIEWS: { name: string; format: MessageFormat; transport?: 'teams' | 'discord' }[] = [
    { name: 'Rich email', format: 'rich' },
    { name: 'Plain email', format: 'plain' },
    { name: 'Short (SMS)', format: 'short' },
    { name: 'Teams detail', format: 'card', transport: 'teams' },
    { name: 'Teams summary', format: 'summary', transport: 'teams' },
    { name: 'Discord detail', format: 'card', transport: 'discord' },
    { name: 'Discord summary', format: 'summary', transport: 'discord' },
];

/**
 * The variables a template can use (App\Actions\Alerts\Messages\AlertContext), grouped for the
 * editor. Clicking one puts `insert` at the cursor of the last field that had focus.
 */
const VARIABLE_GROUPS: { name: string; color: string; vars: { name: string; insert?: string; hint: string }[] }[] = [
    {
        name: 'Alert',
        color: 'text-emerald-300',
        vars: [
            { name: 'alert.emoji', hint: 'The state as an emoji: ⚠️, 🔄 or ✅' },
            { name: 'alert.state', hint: 'The state as a word: ALERT, UPDATE or RESOLVED' },
            { name: 'alert.label', hint: 'What it is about: DOWN, STILL DOWN, HIGH UTILISATION... In a recovery UP, UTILISATION...' },
            { name: 'alert.label_short', hint: 'The same in one short word: DOWN, UTIL, PORT...' },
            { name: 'alert.subject', hint: 'The device name and IP, with the port, probe or metric; or the message when there is no device' },
            { name: 'alert.message', hint: 'The one-line alert message. In a recovery, still the original alert' },
            { name: 'alert.resolved_message', hint: 'How things are now, e.g. "core-sw-01 (10.20.0.2) is back up." (recovery only)' },
            { name: 'alert.kind_label', hint: 'The alert condition, e.g. Device down' },
            { name: 'alert.started_at', insert: '{{ alert.started_at | date: "%H:%M %Z" }}', hint: 'When the problem started (a date: format it)' },
            { name: 'alert.resolved_at', insert: '{{ alert.resolved_at | date: "%H:%M %Z" }}', hint: 'When it cleared (recovery only)' },
            { name: 'alert.duration', hint: '"14 min", "2 h 5 min"' },
            { name: 'alert.sustained_minutes', hint: 'How long it held before it notified' },
            { name: 'alert.resolved', insert: '{% if alert.resolved %}{% endif %}', hint: 'true in a recovery' },
            { name: 'alert.update', insert: '{% if alert.update %}{% endif %}', hint: 'true in a recovery while devices behind it are still down (policies that send updates)' },
            { name: 'alert.follow_up', insert: '{% if alert.follow_up %}{% endif %}', hint: 'true in the messages after the first, as more devices come back' },
            { name: 'alert.still_down', insert: '{% if alert.still_down %}{% endif %}', hint: 'true when a device is still down after the one it was behind came back' },
            { name: 'alert.original', insert: '{% if alert.original %}The original alert was: {{ alert.original }}{% endif %}', hint: 'The message of the alert that began the outage (recoveries and STILL DOWN)' },
            { name: 'alert.restarted', insert: '{% if alert.restarted %}{% endif %}', hint: 'In a device-down recovery: true if it restarted, false if it did not, empty when not known' },
            { name: 'known', insert: '{% for f in known %}\n- {% if f.strong %}**{{ f.strong }}** {% endif %}{% if f.cause %}***{{ f.cause }}*** {% endif %}{{ f.text }}\n{% endfor %}', hint: 'What is known about a device-down outage, a line each: how long, whether it restarted, the likely cause. Each has key, strong, cause and text' },
            { name: 'policy.name', hint: 'The alert policy' },
        ],
    },
    {
        name: 'Device',
        color: 'text-sky-300',
        vars: [
            { name: 'device.name', hint: 'Empty for alerts not about one device: wrap in {% if device %}' },
            { name: 'device.ip', hint: 'Management IP' },
            { name: 'device.site', hint: 'Site name' },
            { name: 'device.site_url', hint: 'The site\'s page. Empty without a site' },
            { name: 'device.site_smokeshow_url', insert: '([Open site Smokeshow]({{ device.site_smokeshow_url }}))', hint: 'Every device at the site, in Smokeshow. Empty without a site' },
            { name: 'device.status', hint: 'up, down or unknown' },
            { name: 'device.type', hint: 'router, switch, ap...' },
            { name: 'device.vendor', hint: 'Vendor' },
            { name: 'device.model', hint: 'Model' },
            { name: 'device.last_rtt_ms', hint: 'Last ping reply time' },
            { name: 'device.last_ping_at', insert: '{{ device.last_ping_at | date: "%H:%M" }}', hint: 'Last ping time' },
            { name: 'device.parent.name', hint: 'The upstream device, if set. Also ip and status' },
            { name: 'device.parent.url', hint: 'Its page in My Mate' },
            { name: 'device.agent', hint: 'The remote agent that polls it' },
            { name: 'device.url', hint: 'Its page in My Mate' },
            { name: 'device.events_url', hint: 'Its Events tab. Also graphs_url and neighbors_url' },
            { name: 'device.smokeshow_url', hint: 'It in Smokeshow. Also topology_url' },
            {
                name: 'device.maps',
                insert: '{% for m in device.maps %}\n- [{{ m.name }}]({{ m.url }}) ([Availability]({{ m.availability_url }}), [Smokeshow]({{ m.smokeshow_url }}))\n{% endfor %}',
                hint: 'The maps it is on: name, url, availability_url, outages_url, smokeshow_url and topology_url',
            },
            { name: 'interface.name', hint: 'The port, for interface alerts' },
            { name: 'link.name', hint: 'The two ends, for link alerts' },
        ],
    },
    {
        name: 'Dependents',
        color: 'text-amber-300',
        vars: [
            { name: 'dependents_count', hint: 'Devices behind this one that the policy covers. In a recovery, those still down as of the last message' },
            { name: 'dependents_down', hint: 'How many of them are down' },
            { name: 'dependents_up', hint: 'How many of them are up' },
            { name: 'dependents', insert: '{% for d in dependents limit: 25 %}\n- {{ d.name }} ({{ d.ip }}){% if d.down %} · down{% endif %}\n{% endfor %}', hint: 'The list (up to 100): name, ip, down, separate (it has an alert of its own) and uptime (once it is back)' },
        ],
    },
    {
        name: 'Several devices',
        color: 'text-teal-300',
        vars: [
            { name: 'devices', insert: '{% for d in devices limit: 25 %}\n- [{{ d.name }}]({{ d.url }})\n{% endfor %}', hint: 'Every device the message is about, with the same fields as device. More than one when several share a STILL DOWN' },
            { name: 'parent.name', hint: 'The upstream device, if they all have the same one. Also ip, status and url' },
            { name: 'maps', insert: '{% for m in maps %}\n- [{{ m.name }}]({{ m.url }})\n{% endfor %}', hint: 'The maps any of them is on, each once. Same fields as device.maps' },
            { name: 'sites', insert: '{% for s in sites %}\n- [{{ s.name }}]({{ s.url }})\n{% endfor %}', hint: 'Their sites, each once: name, url, availability_url, outages_url, smokeshow_url and topology_url' },
            { name: 'group', insert: '{% if group %}{{ group.down }} of {{ group.total }} still down{% endif %}', hint: 'Only when several share a message: count, total, down, up, upstream, url (the page of the upstream device), and list (every device of the outage: name, ip, down, uptime, parent)' },
        ],
    },
    {
        name: 'Graphs',
        color: 'text-rose-300',
        vars: [
            { name: 'latency', insert: '\n\n{% graph "latency" %}\n\n', hint: 'Latency and packet loss around the alert: a picture in a rich email, a link in a plain one' },
            { name: 'bandwidth', insert: '\n\n{% graph "bandwidth" %}\n\n', hint: 'Traffic on the port or link the alert is about, or on the link to the upstream device, or else its "wan" port' },
            { name: 'latency, 6 h before', insert: '\n\n{% graph "latency" window: "6h" %}\n\n', hint: 'How far back from the start of the alert it goes: m, h or d. Without a window, 60 minutes (30 for a recovery)' },
        ],
    },
    {
        name: 'Links',
        color: 'text-violet-300',
        vars: [
            { name: 'links.alerts', hint: 'The Alerts page' },
            { name: 'app.url', hint: 'This My Mate' },
            { name: 'timezone', hint: 'The time zone times are written in' },
        ],
    },
];

/** A value that settles `ms` after it stops changing. */
function useDebounced<T>(value: T, ms: number): T {
    const [settled, setSettled] = useState(value);
    useEffect(() => {
        const t = setTimeout(() => setSettled(value), ms);
        return () => clearTimeout(t);
    }, [value, ms]);
    return settled;
}

const TIMEZONES: string[] = (() => {
    try {
        return (Intl as unknown as { supportedValuesOf?: (k: string) => string[] }).supportedValuesOf?.('timeZone') ?? ['UTC'];
    } catch {
        return ['UTC'];
    }
})();

function TimezoneSetting({ isAdmin }: { isAdmin: boolean }) {
    const { data } = useAlertMessageSettings();
    const save = useSaveAlertMessageSettings();
    const current = data?.timezone ?? 'UTC';
    const options = TIMEZONES.includes(current) ? TIMEZONES : [current, ...TIMEZONES];
    return (
        <label className="block space-y-1 text-xs text-white/55">
            <span>Times in messages</span>
            <select
                className={field}
                value={current}
                disabled={!isAdmin || save.isPending}
                onChange={(e) =>
                    save.mutate(
                        { timezone: e.target.value },
                        { onError: (err) => pushToast({ title: 'Couldn\'t save the time zone', detail: validationMessage(err), tone: 'down' }) },
                    )
                }
            >
                {options.map((tz) => (
                    <option key={tz} value={tz}>
                        {tz}
                    </option>
                ))}
            </select>
            <span className="block text-[11px] text-white/35">For every transport. The server itself runs in UTC.</span>
        </label>
    );
}

/** What's being edited: a saved template, a new one, or the built-in one (read-only). */
type Selection = { kind: 'builtin' } | { kind: 'saved'; id: number } | { kind: 'new' };

interface Draft {
    id?: number;
    name: string;
    description: string;
    content: AlertTemplateContent;
}

const copyContent = (c: AlertTemplateContent): AlertTemplateContent => JSON.parse(JSON.stringify(c));

export function TemplatesView({ isAdmin }: { isAdmin: boolean }) {
    const { data: list } = useAlertTemplates();
    const save = useSaveAlertTemplate();
    const del = useDeleteAlertTemplate();
    const [selection, setSelection] = useState<Selection>({ kind: 'builtin' });
    const [draft, setDraft] = useState<Draft | null>(null);
    const [deleting, setDeleting] = useState<AlertTemplate | null>(null);
    // What to do once the user agrees to lose unsaved changes.
    const [discarding, setDiscarding] = useState<{ go: () => void } | null>(null);

    const builtin = list?.builtin;
    const templates = list?.data ?? [];
    const selected = selection.kind === 'saved' ? templates.find((t) => t.id === selection.id) : undefined;
    const readOnly = selection.kind === 'builtin' || !isAdmin;

    // Load the draft when the selection (or the saved copy behind it) changes.
    const sourceKey = selection.kind === 'saved' ? `saved:${selection.id}:${selected?.updated_at}` : selection.kind;
    useEffect(() => {
        if (selection.kind === 'builtin' && builtin) {
            setDraft({ name: builtin.name, description: '', content: copyContent(builtin.content) });
        } else if (selection.kind === 'saved' && selected) {
            setDraft({ id: selected.id, name: selected.name, description: selected.description ?? '', content: copyContent(selected.content) });
        }
        // 'new' sets its own draft
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [sourceKey, builtin !== undefined]);

    const original = selection.kind === 'saved' ? selected : undefined;
    const dirty =
        selection.kind === 'new' ||
        (original !== undefined &&
            draft !== null &&
            (draft.name !== original.name ||
                draft.description !== (original.description ?? '') ||
                JSON.stringify(draft.content) !== JSON.stringify(original.content)));

    /** Run `go` now, or after asking when it would throw away unsaved changes. */
    const leave = (go: () => void) => (dirty && isAdmin ? setDiscarding({ go }) : go());

    function startFrom(name: string, content: AlertTemplateContent) {
        setSelection({ kind: 'new' });
        setDraft({ name, description: '', content: copyContent(content) });
    }

    function uniqueName(base: string): string {
        const names = new Set(templates.map((t) => t.name));
        if (!names.has(base)) return base;
        for (let i = 2; ; i++) if (!names.has(`${base} ${i}`)) return `${base} ${i}`;
    }

    function submit() {
        if (!draft) return;
        save.mutate(
            { id: draft.id, name: draft.name, description: draft.description || null, content: draft.content },
            {
                onSuccess: (t) => {
                    pushToast({ title: draft.id ? 'Template saved' : 'Template added', tone: 'info' });
                    setSelection({ kind: 'saved', id: t.id });
                },
                onError: (e) => pushToast({ title: 'Couldn\'t save the template', detail: validationMessage(e), tone: 'down' }),
            },
        );
    }

    return (
        <div className="grid gap-4 lg:grid-cols-[220px_minmax(0,1fr)] 2xl:grid-cols-[220px_minmax(0,1fr)_minmax(0,1fr)]">
            <aside className={`${card} space-y-2 self-start`} aria-label="Templates">
                <div className="flex items-center justify-between">
                    <h2 className="text-sm font-bold text-white">Templates</h2>
                    {isAdmin && builtin && (
                        <button
                            onClick={() => leave(() => startFrom(uniqueName('New template'), builtin.content))}
                            className="flex items-center gap-1 rounded-full bg-white/[0.04] px-2.5 py-1 text-xs font-medium text-white/70 ring-1 ring-white/10 hover:text-white"
                        >
                            <Plus weight="bold" className="h-3 w-3" /> New
                        </button>
                    )}
                </div>
                <button
                    onClick={() => selection.kind !== 'builtin' && leave(() => setSelection({ kind: 'builtin' }))}
                    className={`w-full rounded-xl px-3 py-2 text-left ring-1 ${selection.kind === 'builtin' ? 'bg-emerald-500/10 ring-emerald-400/30' : 'ring-white/[0.06] hover:bg-white/[0.03]'}`}
                >
                    <span className="flex items-center gap-1.5 text-sm font-semibold text-white">
                        {builtin?.name ?? 'Built-in default'} <LockSimple className="h-3 w-3 text-white/45" aria-label="Read only" />
                    </span>
                    <span className="text-[11px] text-white/45">Used by transports without a template</span>
                </button>
                {selection.kind === 'new' && (
                    <div className="rounded-xl bg-emerald-500/10 px-3 py-2 ring-1 ring-emerald-400/30">
                        <span className="text-sm font-semibold text-white">{draft?.name || 'New template'}</span>
                        <span className="block text-[11px] text-white/45">Not saved yet</span>
                    </div>
                )}
                {templates.map((t) => (
                    <button
                        key={t.id}
                        onClick={() => !(selection.kind === 'saved' && selection.id === t.id) && leave(() => setSelection({ kind: 'saved', id: t.id }))}
                        className={`w-full rounded-xl px-3 py-2 text-left ring-1 ${selection.kind === 'saved' && selection.id === t.id ? 'bg-emerald-500/10 ring-emerald-400/30' : 'ring-white/[0.06] hover:bg-white/[0.03]'}`}
                    >
                        <span className="block truncate text-sm font-semibold text-white">{t.name}</span>
                        <span className="text-[11px] text-white/45">
                            {t.transports_count === 0 ? 'Not used' : `${t.transports_count} transport${t.transports_count === 1 ? '' : 's'}`}
                            {' · '}
                            {Object.keys(t.content.versions).length} version{Object.keys(t.content.versions).length === 1 ? '' : 's'}
                        </span>
                    </button>
                ))}
                <div className="border-t border-white/[0.06] pt-3">
                    <TimezoneSetting isAdmin={isAdmin} />
                </div>
            </aside>

            {draft ? (
                <TemplateEditor
                    key={selection.kind === 'saved' ? `s${selection.id}` : selection.kind}
                    draft={draft}
                    onChange={setDraft}
                    readOnly={readOnly}
                    builtin={selection.kind === 'builtin'}
                    dirty={dirty}
                    saving={save.isPending}
                    onSave={submit}
                    onRevert={() => {
                        if (selection.kind === 'new') setSelection({ kind: 'builtin' });
                        else if (original) setDraft({ id: original.id, name: original.name, description: original.description ?? '', content: copyContent(original.content) });
                    }}
                    onDuplicate={isAdmin ? () => startFrom(uniqueName(`${draft.name} copy`), draft.content) : undefined}
                    onDelete={isAdmin && selected ? () => setDeleting(selected) : undefined}
                    usedBy={selected?.transports_count ?? 0}
                    canPreview={isAdmin}
                />
            ) : (
                <div className={card}>
                    <p className="text-xs text-white/40">Loading...</p>
                </div>
            )}

            {discarding && (
                <ConfirmDialog
                    title="Discard changes"
                    icon={<Warning weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            <span className="font-semibold text-white/85">{draft?.name || 'This template'}</span> has changes that aren't saved.
                        </>
                    }
                    confirmLabel="Discard"
                    tone="danger"
                    onConfirm={() => {
                        discarding.go();
                        setDiscarding(null);
                    }}
                    onClose={() => setDiscarding(null)}
                />
            )}

            {deleting && (
                <ConfirmDialog
                    title="Delete template"
                    icon={<Trash weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Delete the template <span className="font-semibold text-white/85">{deleting.name}</span>?
                            {deleting.transports_count > 0 &&
                                ` ${deleting.transports_count} transport${deleting.transports_count === 1 ? '' : 's'} will use the built-in template instead.`}
                        </>
                    }
                    confirmLabel="Delete"
                    tone="danger"
                    busy={del.isPending}
                    onConfirm={() =>
                        del.mutate(deleting.id, {
                            onSuccess: () => {
                                setDeleting(null);
                                setSelection({ kind: 'builtin' });
                            },
                            onError: () => {
                                pushToast({ title: 'Couldn\'t delete the template', tone: 'down' });
                                setDeleting(null);
                            },
                        })
                    }
                    onClose={() => setDeleting(null)}
                />
            )}
        </div>
    );
}

function TemplateEditor({
    draft,
    onChange,
    readOnly,
    builtin,
    dirty,
    saving,
    onSave,
    onRevert,
    onDuplicate,
    onDelete,
    usedBy,
    canPreview,
}: {
    canPreview: boolean;
    draft: Draft;
    onChange: (d: Draft) => void;
    readOnly: boolean;
    builtin: boolean;
    dirty: boolean;
    saving: boolean;
    onSave: () => void;
    onRevert: () => void;
    onDuplicate?: () => void;
    onDelete?: () => void;
    usedBy: number;
}) {
    const [version, setVersion] = useState<VersionKey>('general');
    const [which, setWhich] = useState<Which>('alert');
    const [shown, setShown] = useState(PREVIEWS[0]);
    const { format, transport } = shown;
    const [device, setDevice] = useState<PickedDevice | null>(null);
    // A General version previews as this kind of alert.
    const [previewKind, setPreviewKind] = useState<AlertConditionType>('device_down');
    const lastField = useRef<{ name: FieldName; el: HTMLInputElement | HTMLTextAreaElement } | null>(null);

    const versions = draft.content.versions;
    const versionKeys = (['general', ...ALERT_CONDITIONS.map((c) => c.value)] as VersionKey[]).filter((k) => versions[k]);
    const missing = ALERT_CONDITIONS.filter((c) => !versions[c.value]);
    const part = versions[version]?.[which] ?? emptyPart();

    useEffect(() => {
        if (!versions[version]) setVersion('general');
    }, [versions, version]);

    function setPart(name: FieldName, value: string) {
        const current = versions[version] ?? { alert: emptyPart(), recovery: emptyPart() };
        onChange({
            ...draft,
            content: { versions: { ...versions, [version]: { ...current, [which]: { ...current[which], [name]: value } } } },
        });
    }

    function addVersion(k: AlertConditionType) {
        const general = versions.general ?? { alert: emptyPart(), recovery: emptyPart() };
        onChange({ ...draft, content: { versions: { ...versions, [k]: JSON.parse(JSON.stringify(general)) } } });
        setVersion(k);
    }

    function removeVersion(k: AlertConditionType) {
        const next = { ...versions };
        delete next[k];
        onChange({ ...draft, content: { versions: next } });
        setVersion('general');
    }

    function insert(text: string) {
        const f = lastField.current;
        if (readOnly || !f) return;
        const { el, name } = f;
        const start = el.selectionStart ?? el.value.length;
        const end = el.selectionEnd ?? start;
        const next = el.value.slice(0, start) + text + el.value.slice(end);
        setPart(name, next);
        requestAnimationFrame(() => {
            el.focus();
            el.setSelectionRange(start + text.length, start + text.length);
        });
    }

    const track = (name: FieldName) => ({
        onFocus: (e: FocusEvent<HTMLInputElement | HTMLTextAreaElement>) => {
            lastField.current = { name, el: e.currentTarget };
        },
    });

    const condition: AlertConditionType = version === 'general' ? previewKind : version;
    const previewInput = useDebounced(
        useMemo(
            () => ({ content: draft.content, condition, recovery: which === 'recovery', format, transport, device_id: device?.id ?? null }),
            [draft.content, condition, which, format, transport, device?.id],
        ),
        400,
    );
    // The preview is a POST, so admin-only like the rest of the editor.
    const preview = useTemplatePreview(canPreview ? previewInput : null);
    const problems = preview.data;
    const path = (f: FieldName) => `versions.${version}.${which}.${f}`;
    const fieldError = (f: FieldName) => problems?.errors[path(f)];
    const fieldWarning = (f: FieldName) => problems?.warnings[path(f)];
    const errorCount = Object.keys(problems?.errors ?? {}).length;
    const warningCount = Object.keys(problems?.warnings ?? {}).length;

    const problem = (f: FieldName) =>
        fieldError(f) ? (
            <p className="flex items-start gap-1 px-1 text-[11px] text-rose-300">
                <X weight="bold" className="mt-0.5 h-3 w-3 shrink-0" /> {fieldError(f)}
            </p>
        ) : fieldWarning(f) ? (
            <p className="flex items-start gap-1 px-1 text-[11px] text-amber-300">
                <Warning weight="bold" className="mt-0.5 h-3 w-3 shrink-0" /> {fieldWarning(f)}
            </p>
        ) : null;

    const editor = (
        <section className={`${card} space-y-3`} aria-label="Editor">
            <div className="flex flex-wrap items-end gap-3">
                <label className="min-w-[200px] flex-1 space-y-1 text-xs text-white/55">
                    <span>Name</span>
                    <input className={field} value={draft.name} readOnly={readOnly} onChange={(e) => onChange({ ...draft, name: e.target.value })} />
                </label>
                <span className="pb-2 text-xs text-white/45">
                    {builtin ? 'Read only: duplicate it to make changes.' : usedBy > 0 ? `Used by ${usedBy} transport${usedBy === 1 ? '' : 's'}` : 'Not used by any transport yet'}
                </span>
            </div>
            {!builtin && (
                <input
                    className={field}
                    placeholder="Description (optional)"
                    value={draft.description}
                    readOnly={readOnly}
                    onChange={(e) => onChange({ ...draft, description: e.target.value })}
                />
            )}

            <div className="space-y-1.5">
                <span className="text-xs text-white/55">Versions by alert kind</span>
                <div className="flex flex-wrap items-center gap-1.5">
                    {versionKeys.map((k) => (
                        <span key={k} className="inline-flex items-center">
                            <button onClick={() => setVersion(k)} className={pill(version === k)}>
                                {k === 'general' ? 'General' : conditionLabel(k).split(' (')[0]}
                            </button>
                            {k !== 'general' && version === k && !readOnly && (
                                <button onClick={() => removeVersion(k)} title="Remove this version" className="ml-0.5 rounded-full p-1 text-white/40 hover:text-rose-300">
                                    <X weight="bold" className="h-3 w-3" />
                                </button>
                            )}
                        </span>
                    ))}
                    {!readOnly && missing.length > 0 && (
                        <select
                            value=""
                            onChange={(e) => e.target.value && addVersion(e.target.value as AlertConditionType)}
                            className="rounded-full bg-transparent px-3 py-1 text-xs text-white/55 ring-1 ring-dashed ring-white/20 outline-none"
                        >
                            <option value="">+ Version for...</option>
                            {missing.map((c) => (
                                <option key={c.value} value={c.value}>
                                    {c.label}
                                </option>
                            ))}
                        </select>
                    )}
                </div>
                <p className="text-[11px] text-white/35">Alert kinds without their own version use General.</p>
            </div>

            <div role="tablist" aria-label="Message" className="inline-flex gap-1 rounded-full bg-white/[0.04] p-0.5 ring-1 ring-white/[0.08]">
                {(['alert', 'recovery'] as Which[]).map((w) => (
                    <button key={w} role="tab" aria-selected={which === w} onClick={() => setWhich(w)} className={`rounded-full px-4 py-1 text-xs ${which === w ? 'bg-white/10 font-semibold text-white' : 'text-white/55 hover:text-white'}`}>
                        {w === 'alert' ? 'Alert' : 'Recovery'}
                    </button>
                ))}
            </div>

            <label className="block space-y-1 text-xs text-white/55">
                <span>Subject (plain text, one line)</span>
                <input className={code} value={part.subject} readOnly={readOnly} onChange={(e) => setPart('subject', e.target.value)} {...track('subject')} />
                {problem('subject')}
            </label>
            <label className="block space-y-1 text-xs text-white/55">
                <span className="flex flex-wrap justify-between gap-2">
                    <span>Body (Markdown + Liquid)</span>
                    <span className="text-white/35">
                        <span className="font-mono text-emerald-300/80">{'{{ value }}'}</span> · <span className="font-mono text-violet-300/80">{'{% logic %}'}</span>
                    </span>
                </span>
                <textarea className={`${code} min-h-[320px] resize-y`} spellCheck={false} value={part.body} readOnly={readOnly} onChange={(e) => setPart('body', e.target.value)} {...track('body')} />
                {problem('body')}
            </label>
            <label className="block space-y-1 text-xs text-white/55">
                <span>Short line (SMS). Empty: the subject is used.</span>
                <input className={code} value={part.short} readOnly={readOnly} onChange={(e) => setPart('short', e.target.value)} {...track('short')} />
                {problem('short')}
            </label>

            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                {errorCount > 0 ? (
                    <span className="flex items-center gap-1 text-rose-300">
                        <X weight="bold" className="h-3.5 w-3.5" /> {errorCount} error{errorCount === 1 ? '' : 's'}: fix before saving
                    </span>
                ) : warningCount > 0 ? (
                    <span className="flex items-center gap-1 text-amber-300">
                        <Warning weight="bold" className="h-3.5 w-3.5" /> {warningCount} warning{warningCount === 1 ? '' : 's'}
                    </span>
                ) : (
                    <span className="flex items-center gap-1 text-emerald-300">
                        <CheckCircle weight="bold" className="h-3.5 w-3.5" /> No problems found
                    </span>
                )}
                {problems && (
                    <span className={problems.short_length > SHORT_LIMIT ? 'text-amber-300' : 'text-white/45'}>
                        Short line {problems.short_length} / {SHORT_LIMIT} characters
                    </span>
                )}
                {errorCount + warningCount > 0 && Object.keys({ ...problems?.errors, ...problems?.warnings }).some((p) => !p.startsWith(`versions.${version}.${which}.`)) && (
                    <span className="text-white/45">Some are in other versions or in Recovery/Alert.</span>
                )}
            </div>

            <div className="flex flex-wrap items-center gap-2">
                {!readOnly && (
                    <>
                        <button
                            onClick={onSave}
                            disabled={saving || !dirty || draft.name.trim() === '' || errorCount > 0}
                            className="rounded-full bg-emerald-500 px-4 py-1.5 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                        >
                            {saving ? 'Saving...' : 'Save'}
                        </button>
                        <button onClick={onRevert} disabled={!dirty} className="rounded-full px-3 py-1.5 text-sm text-white/55 ring-1 ring-white/10 hover:text-white/90 disabled:opacity-40">
                            {draft.id ? 'Revert' : 'Cancel'}
                        </button>
                    </>
                )}
                {onDuplicate && (
                    <button onClick={onDuplicate} className="flex items-center gap-1.5 rounded-full px-3 py-1.5 text-sm text-white/70 ring-1 ring-white/10 hover:text-white">
                        <Copy weight="bold" className="h-3.5 w-3.5" /> Duplicate
                    </button>
                )}
                {onDelete && (
                    <button onClick={onDelete} className="ml-auto flex items-center gap-1.5 rounded-full px-3 py-1.5 text-sm text-white/55 ring-1 ring-white/10 hover:bg-rose-500/10 hover:text-rose-300">
                        <Trash weight="bold" className="h-3.5 w-3.5" /> Delete
                    </button>
                )}
            </div>

            <div className="space-y-2 border-t border-white/[0.06] pt-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h3 className="text-xs font-bold text-white">Variables</h3>
                    {!readOnly && <span className="text-[11px] text-white/35">Click one to insert it at the cursor</span>}
                </div>
                {VARIABLE_GROUPS.map((g) => (
                    <div key={g.name} className="flex flex-wrap items-baseline gap-1.5">
                        <span className="w-20 shrink-0 text-[11px] text-white/45">{g.name}</span>
                        {g.vars.map((v) => (
                            <button
                                key={v.name}
                                title={v.hint}
                                onMouseDown={(e) => e.preventDefault() /* keep the field's cursor */}
                                onClick={() => insert(v.insert ?? `{{ ${v.name} }}`)}
                                className={`rounded-md bg-white/[0.04] px-2 py-0.5 font-mono text-[11px] ring-1 ring-white/10 ${g.color} ${readOnly ? 'cursor-default' : 'hover:bg-white/[0.08]'}`}
                            >
                                {v.name}
                            </button>
                        ))}
                    </div>
                ))}
                <p className="text-[11px] text-white/35">
                    Liquid filters work too: <span className="font-mono">upcase</span>, <span className="font-mono">default: "none"</span>,{' '}
                    <span className="font-mono">date: "%H:%M"</span>, <span className="font-mono">truncate: 40</span>.
                </p>
            </div>
        </section>
    );

    const previewPanel = (
        <section className={`${card} space-y-3 lg:col-start-2 2xl:col-start-auto`} aria-label="Preview">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-sm font-bold text-white">Preview · {which === 'alert' ? 'Alert' : 'Recovery'}</h2>
                <div className="w-60">
                    <DevicePicker value={device} onChange={setDevice} noneLabel="Sample data" placeholder="Sample data" />
                </div>
            </div>
            <div className="flex flex-wrap items-center gap-1.5">
                {PREVIEWS.map((p) => (
                    <button key={p.name} onClick={() => setShown(p)} className={pill(shown === p)}>
                        {p.name}
                    </button>
                ))}
                {version === 'general' && (
                    <select
                        value={previewKind}
                        onChange={(e) => setPreviewKind(e.target.value as AlertConditionType)}
                        className="ml-auto rounded-full bg-white/[0.03] px-3 py-1 text-xs text-white/70 ring-1 ring-white/10 outline-none"
                        title="General is used for every kind without its own version: preview it as one of them"
                    >
                        {ALERT_CONDITIONS.filter((c) => !versions[c.value]).map((c) => (
                            <option key={c.value} value={c.value}>
                                As: {c.label}
                            </option>
                        ))}
                    </select>
                )}
            </div>
            {problems?.fallback && (
                <p className="rounded-lg bg-amber-500/10 px-3 py-2 text-xs text-amber-200 ring-1 ring-amber-400/20">
                    This template fails to render, so an alert would use the built-in template. That is what is shown.
                </p>
            )}
            {(format === 'rich' || format === 'card') && problems?.graphs_available === false && (
                <p className="rounded-lg bg-white/[0.03] px-3 py-2 text-xs text-white/55 ring-1 ring-white/10">
                    This server can't draw graphs because resvg isn't installed (see BUILD.md), so messages link to them instead.
                </p>
            )}
            {!problems ? (
                <p className="text-xs text-white/40">
                    {!canPreview ? 'The preview is for admins.' : preview.isError ? 'Couldn\'t render the preview.' : 'Rendering...'}
                </p>
            ) : format === 'short' ? (
                <div className="space-y-2 rounded-xl bg-white/[0.02] p-4 ring-1 ring-white/[0.06]">
                    <div className="max-w-xs rounded-2xl rounded-bl-sm bg-white/10 px-3 py-2 text-sm whitespace-pre-wrap text-white">{problems.text}</div>
                    <p className="text-[11px] text-white/40">
                        {problems.text.length} characters{problems.short_length > problems.text.length ? `, cut from ${problems.short_length}` : ''}. The transport sets
                        the limit (default {SHORT_LIMIT}).
                    </p>
                </div>
            ) : (
                <div className="overflow-hidden rounded-xl ring-1 ring-white/[0.08]">
                    <div className="space-y-0.5 border-b border-white/[0.06] bg-white/[0.03] px-3 py-2 text-xs">
                        <div className="text-white/45">
                            {transport ? 'Title' : 'Subject'}: <span className="font-medium text-white">{problems.subject}</span>
                        </div>
                        {problems.bytes !== null && (
                            <div className="text-white/45">
                                {(problems.bytes / 1000).toFixed(1)} of the 28 KB Teams takes. Graphs that don't fit become links. Teams' own look differs a little.
                            </div>
                        )}
                        {problems.characters !== null && (
                            <div className="text-white/45">
                                {problems.characters} of the 6,000 characters Discord takes. Text over that is cut from the end. Discord's own look differs a little.
                            </div>
                        )}
                    </div>
                    {problems.html ? (
                        // Sandboxed (no scripts, no same-origin): the HTML is ours, but names in it come from the network.
                        <iframe title={`${shown.name} preview`} sandbox="" srcDoc={problems.html} className="h-[640px] w-full bg-white" />
                    ) : (
                        <pre className="max-h-[640px] overflow-auto bg-black/30 p-4 font-mono text-[12px] leading-relaxed whitespace-pre-wrap text-white/85">{problems.text}</pre>
                    )}
                </div>
            )}
            <p className="text-[11px] text-white/35">
                {device ? `${device.name}'s real details, around a made-up outage.` : 'Made-up sample data.'}
            </p>
        </section>
    );

    return (
        <>
            {editor}
            {previewPanel}
        </>
    );
}
