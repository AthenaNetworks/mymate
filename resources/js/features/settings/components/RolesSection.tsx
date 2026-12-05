import { useState } from 'react';
import { ClockCounterClockwise, IdentificationCard, LockSimple, PencilSimple, Plus, Trash } from '@phosphor-icons/react';
import { ConfirmDialog } from '../../../components/Dialog';
import { pushToast } from '../../../lib/toast';
import { relativeTime } from '../../../lib/relativeTime';
import { useAuditLog, useDeleteRole, useRoles, useSaveRole, type RoleInput } from '../api/roles';
import { useUserGroups } from '../api/userGroups';
import { useUsers } from '../api/users';
import { MapChecklist } from './MapChecklist';
import type { AuditEntry, Permission, PermissionInfo, Role } from '../../../types';

const card = 'min-w-0 rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';
const field =
    'w-full rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none placeholder:text-white/30 ' +
    'transition duration-300 ease-fluid focus:bg-white/[0.05] focus:ring-2 focus:ring-emerald-400/60';
const chip = (on: boolean) =>
    `rounded-full px-2.5 py-1 text-xs ring-1 transition ${on ? 'bg-emerald-500/15 text-emerald-200 ring-emerald-400/30' : 'bg-white/[0.03] text-white/55 ring-white/10 hover:text-white/80'}`;

function firstError(e: unknown, fields: string[]): string | null {
    const errors = (e as { response?: { data?: { errors?: Record<string, string[]> } } })?.response?.data?.errors;
    for (const f of fields) {
        const hit = Object.entries(errors ?? {}).find(([k]) => k === f || k.startsWith(`${f}.`));
        if (hit?.[1]?.[0]) return hit[1][0];
    }
    return null;
}

function toggle(list: number[] | undefined, id: number): number[] {
    const ids = list ?? [];
    return ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id];
}

/**
 * What to send for an assignment list on a role edit: nothing when it wasn't changed here, else the
 * toggles made here applied to the latest list. The operator and group forms assign roles too, so
 * the list from when this form opened may be out of date, and sending it would undo those.
 */
function editedIds(initial: number[], edited: number[] | undefined, latest: number[]): number[] | undefined {
    const now = edited ?? [];
    const added = now.filter((id) => !initial.includes(id));
    const removed = initial.filter((id) => !now.includes(id));
    if (added.length === 0 && removed.length === 0) return undefined;
    return [...new Set([...latest, ...added])].filter((id) => !removed.includes(id));
}

/**
 * Custom roles to toggle on an operator or a group (GitHub #122). The built-in roles are the access
 * level, set on the operator itself, so they aren't offered here.
 */
export function RoleChips({ value, onChange, intro }: { value: number[]; onChange: (ids: number[]) => void; intro: string }) {
    const { data } = useRoles();
    const custom = (data?.roles ?? []).filter((r) => !r.built_in);
    if (custom.length === 0) return null;
    return (
        <div className="space-y-1 px-1">
            <p className="text-xs text-white/45">{intro}</p>
            <div className="flex flex-wrap gap-1.5">
                {custom.map((r) => (
                    <button key={r.id} type="button" onClick={() => onChange(toggle(value, r.id))} title={r.description ?? undefined} className={chip(value.includes(r.id))}>
                        {r.name}
                    </button>
                ))}
            </div>
        </div>
    );
}

function permissionLabel(catalogue: PermissionInfo[], key: Permission): string {
    return catalogue.find((p) => p.key === key)?.label ?? key;
}

function RoleForm({ initial, catalogue, onDone }: { initial?: Role; catalogue: PermissionInfo[]; onDone: () => void }) {
    const save = useSaveRole();
    const { data: roles } = useRoles();
    const { data: users } = useUsers();
    const { data: groups } = useUserGroups();
    const [form, setForm] = useState<RoleInput>({
        id: initial?.id,
        name: initial?.name ?? '',
        description: initial?.description ?? '',
        permissions: initial?.permissions ?? [],
        map_scoped: initial?.map_scoped ?? false,
        map_ids: initial?.map_ids ?? [],
        user_ids: initial?.user_ids ?? [],
        group_ids: initial?.group_ids ?? [],
    });
    const [error, setError] = useState<string | null>(null);
    const set = <K extends keyof RoleInput>(k: K, v: RoleInput[K]) => setForm((f) => ({ ...f, [k]: v }));
    // Admins already have every permission, and the server won't take them.
    const candidates = (users ?? []).filter((u) => !u.is_admin);
    const hasWrite = form.permissions.some((k) => catalogue.find((p) => p.key === k)?.kind === 'write');

    function submit() {
        if (save.isPending) return;
        setError(null);
        const input: RoleInput = { ...form };
        if (initial) {
            const latest = roles?.roles.find((r) => r.id === initial.id) ?? initial;
            for (const k of ['map_ids', 'user_ids', 'group_ids'] as const) {
                const ids = editedIds(initial[k], form[k], latest[k]);
                if (ids === undefined) delete input[k];
                else input[k] = ids;
            }
        }
        save.mutate(input, {
            onSuccess: () => {
                pushToast({ title: initial ? 'Role updated' : 'Role added', tone: 'up' });
                onDone();
            },
            onError: (e) => setError(firstError(e, ['name', 'permissions', 'map_ids', 'user_ids', 'group_ids', 'role']) ?? 'Couldn\'t save the role.'),
        });
    }

    return (
        <div className="space-y-2.5 rounded-xl bg-white/[0.03] p-3 ring-1 ring-white/10">
            <input className={field} placeholder="Name - eg Site editors - North" value={form.name} onChange={(e) => set('name', e.target.value)} />
            <input className={field} placeholder="Description (optional)" value={form.description ?? ''} onChange={(e) => set('description', e.target.value)} />

            <div className="space-y-1 px-1">
                <p className="text-xs text-white/45">Lets them (on top of their level)</p>
                {catalogue.map((p) => (
                    <label key={p.key} className="flex cursor-pointer items-center gap-2.5 py-0.5 text-sm text-white/70">
                        <input
                            type="checkbox"
                            checked={form.permissions.includes(p.key)}
                            onChange={(e) => set('permissions', e.target.checked ? [...form.permissions, p.key] : form.permissions.filter((k) => k !== p.key))}
                            className="h-4 w-4 rounded border-white/20 bg-white/[0.05] text-emerald-500 focus:ring-emerald-400/60"
                        />
                        <span>
                            {p.label}{' '}
                            <span className="text-xs text-white/40">
                                - {p.kind === 'read' ? 'for restricted operators, on the devices they can see' : 'recorded in the change log'}
                            </span>
                        </span>
                    </label>
                ))}
            </div>

            {hasWrite && (
                <>
                    <div className="flex flex-wrap gap-1.5 px-1">
                        {[
                            { scoped: false, label: 'Changes on any device they can see' },
                            { scoped: true, label: 'Only on these maps' },
                        ].map((o) => (
                            <button key={String(o.scoped)} type="button" onClick={() => set('map_scoped', o.scoped)} className={chip(form.map_scoped === o.scoped)}>
                                {o.label}
                            </button>
                        ))}
                    </div>
                    {form.map_scoped && <MapChecklist value={form.map_ids ?? []} onChange={(ids) => set('map_ids', ids)} />}
                </>
            )}

            <div className="space-y-1 px-1">
                <p className="text-xs text-white/45">Operators</p>
                {candidates.length === 0 && <p className="text-xs text-white/35">No non-admin operators yet.</p>}
                <div className="flex flex-wrap gap-1.5">
                    {candidates.map((u) => (
                        <button key={u.id} type="button" onClick={() => set('user_ids', toggle(form.user_ids, u.id))} className={chip((form.user_ids ?? []).includes(u.id))}>
                            {u.name}
                        </button>
                    ))}
                </div>
            </div>
            {(groups ?? []).length > 0 && (
                <div className="space-y-1 px-1">
                    <p className="text-xs text-white/45">Groups - every member gets the role</p>
                    <div className="flex flex-wrap gap-1.5">
                        {(groups ?? []).map((g) => (
                            <button key={g.id} type="button" onClick={() => set('group_ids', toggle(form.group_ids, g.id))} className={chip((form.group_ids ?? []).includes(g.id))}>
                                {g.name}
                            </button>
                        ))}
                    </div>
                </div>
            )}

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
 * Roles (GitHub #122), admin only. The built-in ones are the access levels every account already
 * has; custom ones add permissions - a read like Outages for restricted operators, or a limited
 * write such as moving pins on the geo map - to the operators and groups they're given to.
 */
export function RolesSection() {
    const { data } = useRoles();
    const del = useDeleteRole();
    const [adding, setAdding] = useState(false);
    const [editing, setEditing] = useState<number | null>(null);
    const [deleting, setDeleting] = useState<Role | null>(null);
    const catalogue = data?.permissions ?? [];

    return (
        <section className={card}>
            <div className="mb-4 flex items-center justify-between">
                <div className="flex items-center gap-2">
                    <IdentificationCard weight="light" className="h-4 w-4 text-white/40" />
                    <div>
                        <h2 className="text-sm font-bold text-white">Roles</h2>
                        <p className="text-xs text-white/40">Named sets of permissions for operators and groups. A role only ever adds to their level.</p>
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

            {adding && <RoleForm catalogue={catalogue} onDone={() => setAdding(false)} />}

            <div className="mt-3 space-y-2">
                {data?.roles.map((r) =>
                    editing === r.id ? (
                        <RoleForm key={r.id} initial={r} catalogue={catalogue} onDone={() => setEditing(null)} />
                    ) : (
                        <div key={r.id} className="flex items-center gap-3 rounded-xl bg-white/[0.02] px-3 py-2 ring-1 ring-white/[0.06]">
                            {r.built_in && <LockSimple weight="bold" className="h-3.5 w-3.5 shrink-0 text-white/30" aria-label="Built-in" />}
                            <span className="min-w-0 flex-1 truncate text-sm text-white/85" title={r.description ?? undefined}>
                                {r.name}
                                <span className="text-white/35">
                                    {' '}- {r.permissions.length === 0 ? 'no extra permissions' : r.permissions.map((k) => permissionLabel(catalogue, k)).join(', ')}
                                    {r.map_scoped ? `, on ${r.map_ids.length} map${r.map_ids.length === 1 ? '' : 's'}` : ''}
                                </span>
                            </span>
                            <span className="shrink-0 text-[11px] text-white/40">
                                {r.built_in
                                    ? `${r.user_count} account${r.user_count === 1 ? '' : 's'}`
                                    : `${r.user_ids.length} operator${r.user_ids.length === 1 ? '' : 's'}, ${r.group_ids.length} group${r.group_ids.length === 1 ? '' : 's'}`}
                            </span>
                            {!r.built_in && (
                                <>
                                    <button
                                        onClick={() => {
                                            setEditing(r.id);
                                            setAdding(false);
                                        }}
                                        title="Edit"
                                        className="rounded-md p-1 text-white/40 hover:bg-white/5 hover:text-white/80"
                                    >
                                        <PencilSimple weight="bold" className="h-3.5 w-3.5" />
                                    </button>
                                    <button onClick={() => setDeleting(r)} title="Delete" className="rounded-md p-1 text-white/40 hover:bg-rose-500/10 hover:text-rose-300">
                                        <Trash weight="bold" className="h-3.5 w-3.5" />
                                    </button>
                                </>
                            )}
                        </div>
                    ),
                )}
            </div>

            {deleting && (
                <ConfirmDialog
                    title="Delete role"
                    icon={<Trash weight="light" className="h-5 w-5" />}
                    message={
                        <>
                            Delete the role <span className="font-semibold text-white/85">{deleting.name}</span>? Everyone holding it loses what it gave them.
                        </>
                    }
                    confirmLabel="Delete"
                    tone="danger"
                    busy={del.isPending}
                    onConfirm={() =>
                        del.mutate(deleting.id, {
                            onSuccess: () => setDeleting(null),
                            onError: () => {
                                pushToast({ title: 'Couldn\'t delete the role', tone: 'down' });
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

function describeValue(v: unknown): string {
    if (v === null || v === undefined || v === '') return 'empty';
    if (typeof v === 'number') return String(Number(v.toFixed(6)));
    const text = String(v);
    return text.length > 60 ? `${text.slice(0, 57)}...` : text;
}

function describeChange(e: AuditEntry): string {
    const c = e.changes ?? {};
    if (e.action === 'devices.location') {
        const lat = c.latitude?.to ?? null;
        const lng = c.longitude?.to ?? null;
        return lat !== null || lng !== null ? `moved its pin to ${describeValue(lat)}, ${describeValue(lng)}` : 'moved its pin';
    }
    if (e.action === 'devices.note') return `set the note to "${describeValue(c.note?.to)}"`;
    return Object.keys(c).map((k) => `${k}: ${describeValue(c[k]?.from)} to ${describeValue(c[k]?.to)}`).join(', ');
}

/** The latest changes made through limited roles (GitHub #122), so they can be checked. Admin only. */
export function AuditLogSection() {
    const { data, isLoading } = useAuditLog();

    return (
        <section className={card}>
            <div className="mb-4 flex items-center gap-2">
                <ClockCounterClockwise weight="light" className="h-4 w-4 text-white/40" />
                <div>
                    <h2 className="text-sm font-bold text-white">Changes by roles</h2>
                    <p className="text-xs text-white/40">What operators changed with a role&apos;s permission, newest first. Changes by admins aren&apos;t listed.</p>
                </div>
            </div>
            {isLoading && <p className="px-1 text-xs text-white/35">Loading...</p>}
            {data && data.entries.length === 0 && <p className="px-1 text-xs text-white/35">Nothing yet.</p>}
            <ul className="space-y-1.5">
                {data?.entries.map((e) => (
                    <li key={e.id} className="flex items-baseline gap-3 rounded-xl bg-white/[0.02] px-3 py-2 text-xs ring-1 ring-white/[0.06]">
                        <span className="min-w-0 flex-1 text-white/75">
                            <span className="font-semibold text-white/85">{e.user_name}</span> {e.subject_name ? <>on <span className="text-white/85">{e.subject_name}</span> </> : null}
                            {describeChange(e)}
                        </span>
                        <span className="shrink-0 text-[11px] text-white/35" title={new Date(e.created_at).toLocaleString()}>
                            {relativeTime(e.created_at)}
                        </span>
                    </li>
                ))}
            </ul>
            {data && data.total > data.entries.length && (
                <p className="mt-2 px-1 text-[11px] text-white/35">Showing the latest {data.entries.length} of {data.total}. The full log is at GET /api/audit-log.</p>
            )}
        </section>
    );
}
