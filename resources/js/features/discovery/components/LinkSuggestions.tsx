import { useMemo, useState, type MouseEvent } from 'react';
import { ArrowCounterClockwise, Check, CheckCircle, LinkSimple, MagnifyingGlass, Prohibit, X } from '@phosphor-icons/react';
import { useAcceptAllLinkSuggestions, useIgnoreAllLinkSuggestions, useLinkSuggestionAction, useLinkSuggestions } from '../api/linkSuggestions';
import { ConfirmDialog } from '../../../components/Dialog';
import { useIsAdmin } from '../../auth/api/auth';
import { relativeTime } from '../../../lib/relativeTime';
import { pushToast } from '../../../lib/toast';
import { navigateTo } from '../../../lib/shellStore';
import { devicePath } from '../../device-page/lib/location';
import type { LinkSuggestion, LinkSuggestionEnd } from '../../../types';

const protocolLabel: Record<LinkSuggestion['protocol'], string> = { lldp: 'LLDP', cdp: 'CDP', mndp: 'MNDP', fdb: 'MAC table' };

const plural = (n: number, one: string) => `${n} ${one}${n === 1 ? '' : 's'}`;

function errorDetail(e: unknown): string | undefined {
    return (e as { response?: { data?: { message?: string } } })?.response?.data?.message;
}

/** Everything a row shows, plus each device's management IP (not shown). */
function searchText(s: LinkSuggestion): string {
    return [s.a.device_name, s.a.interface_name, s.a.device_ip, s.b.device_name, s.b.interface_name, s.b.device_ip, protocolLabel[s.protocol]]
        .filter(Boolean)
        .join(' ')
        .toLowerCase();
}

/** Case-insensitive; every word must appear somewhere (either end, port, IP or protocol). */
function matchesSearch(s: LinkSuggestion, query: string): boolean {
    const words = query.toLowerCase().split(/\s+/).filter(Boolean);
    if (words.length === 0) return true;
    const text = searchText(s);
    return words.every((w) => text.includes(w));
}

/**
 * A plain left click stays in the app. Anything else (Ctrl / Cmd / Shift / Alt, middle click)
 * is left to the browser, which opens the real href in a new tab or window.
 */
function followInApp(e: MouseEvent<HTMLAnchorElement>, href: string) {
    if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
    e.preventDefault();
    navigateTo(href);
}

function End({ end }: { end: LinkSuggestionEnd }) {
    const deviceHref = devicePath(end.device_id);
    const portHref = end.interface_id ? devicePath(end.device_id, end.interface_id) : null;
    return (
        <span className="min-w-0 truncate">
            <a
                href={deviceHref}
                onClick={(e) => followInApp(e, deviceHref)}
                title="Open the device page (Ctrl-click for a new tab)"
                className="text-white/85 transition-colors duration-300 ease-fluid hover:text-white hover:underline"
            >
                {end.device_name}
            </a>
            {portHref ? (
                <a
                    href={portHref}
                    onClick={(e) => followInApp(e, portHref)}
                    title="Open the port page (Ctrl-click for a new tab)"
                    className="ml-1.5 font-mono text-xs text-white/50 transition-colors duration-300 ease-fluid hover:text-white/85 hover:underline"
                >
                    {end.interface_name ?? 'port'}
                </a>
            ) : (
                <span className={`ml-1.5 font-mono text-xs ${end.interface_name ? 'text-white/50' : 'text-white/25 italic'}`}>
                    {end.interface_name ?? 'port unknown'}
                </span>
            )}
        </span>
    );
}

/**
 * Links neighbour discovery found (GitHub #85): LLDP and CDP over SNMP, and what a MikroTik heard
 * over MNDP. Nothing is drawn until someone accepts it; an ignored one stays ignored.
 */
export function LinkSuggestions() {
    const isAdmin = useIsAdmin();
    const [status, setStatus] = useState<LinkSuggestion['status']>('new');
    const { data: suggestions, isLoading } = useLinkSuggestions(status);
    const accept = useLinkSuggestionAction('accept');
    const ignore = useLinkSuggestionAction('ignore');
    const restore = useLinkSuggestionAction('restore');
    const acceptAll = useAcceptAllLinkSuggestions();
    const ignoreAll = useIgnoreAllLinkSuggestions();
    // The ids are taken when the button is clicked, so a refresh while the dialog is open
    // can't change what is acted on.
    const [pending, setPending] = useState<{ action: 'add' | 'ignore'; ids: number[] } | null>(null);
    // Kept across New / Ignored; cleared when the page is left (component state only).
    const [query, setQuery] = useState('');
    const total = suggestions?.length ?? 0;
    const filtering = query.trim() !== '';
    const shown = useMemo(() => (suggestions ?? []).filter((s) => matchesSearch(s, query)), [suggestions, query]);
    const count = shown.length;

    return (
        <section className="@container space-y-3">
            {/* In a narrow panel (under 28rem: a phone, or the side column on a mid-size screen) the heading
                and New / Ignored share the first row and the bulk buttons get a row of their own below;
                in a wider one all three sit on one row. */}
            <div className="flex flex-wrap items-center gap-2 px-1">
                <p className="mr-auto whitespace-nowrap text-[10px] font-medium uppercase tracking-[0.2em] text-white/30">
                    Suggested links{filtering ? ` - ${count} of ${total}` : total > 0 ? ` - ${total}` : ''}
                </p>
                {isAdmin && status === 'new' && count > 1 && (
                    <div className="order-last flex w-full items-center justify-end gap-2 @md:order-none @md:w-auto">
                        <button
                            onClick={() => setPending({ action: 'add', ids: shown.map((s) => s.id) })}
                            disabled={acceptAll.isPending}
                            className="flex shrink-0 items-center gap-1 whitespace-nowrap rounded-lg px-2 py-1 text-[11px] text-emerald-300 ring-1 ring-emerald-400/25 transition-colors duration-300 ease-fluid hover:bg-emerald-500/10 disabled:opacity-40"
                        >
                            <CheckCircle weight="bold" className="h-3.5 w-3.5" /> {filtering ? `Add ${count} shown` : 'Add all'}
                        </button>
                        <button
                            onClick={() => setPending({ action: 'ignore', ids: shown.map((s) => s.id) })}
                            disabled={ignoreAll.isPending}
                            className="flex shrink-0 items-center gap-1 whitespace-nowrap rounded-lg px-2 py-1 text-[11px] text-white/55 ring-1 ring-white/10 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-rose-300 disabled:opacity-40"
                        >
                            <Prohibit weight="bold" className="h-3.5 w-3.5" /> {filtering ? `Ignore ${count} shown` : 'Ignore all'}
                        </button>
                    </div>
                )}
                <div className="ml-auto flex shrink-0 items-center gap-1 rounded-full @md:ml-0 bg-white/5 p-0.5 text-[11px] ring-1 ring-white/10">
                    {([['New', 'new'], ['Ignored', 'ignored']] as const).map(([label, val]) => (
                        <button
                            key={val}
                            onClick={() => setStatus(val)}
                            className={
                                'rounded-full px-2.5 py-0.5 transition-colors duration-300 ease-fluid ' +
                                (status === val ? 'bg-white/10 text-white/90' : 'text-white/40 hover:text-white/70')
                            }
                        >
                            {label}
                        </button>
                    ))}
                </div>
            </div>

            {(total > 0 || filtering) && (
                <label className="relative block">
                    <span className="sr-only">Search suggested links</span>
                    <MagnifyingGlass weight="light" className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-white/35" />
                    <input
                        type="search"
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        onKeyDown={(e) => e.key === 'Escape' && setQuery('')}
                        placeholder="Search devices, ports, IPs"
                        className="w-full rounded-xl bg-white/[0.03] py-2 pl-9 pr-9 text-sm text-white ring-1 ring-white/10 outline-none transition duration-300 ease-fluid placeholder:text-white/30 focus:bg-white/[0.05] focus:ring-2 focus:ring-emerald-400/60 [&::-webkit-search-cancel-button]:hidden"
                    />
                    {filtering && (
                        <button
                            type="button"
                            onClick={() => setQuery('')}
                            aria-label="Clear search"
                            className="absolute right-1.5 top-1/2 -translate-y-1/2 rounded-lg p-1.5 text-white/40 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-white/80"
                        >
                            <X weight="bold" className="h-3.5 w-3.5" />
                        </button>
                    )}
                </label>
            )}

            <ul className="space-y-1">
                {isLoading && (
                    <li className="flex items-center gap-2 rounded-xl bg-white/[0.02] px-2.5 py-3 ring-1 ring-white/[0.06]">
                        <span className="h-3 w-40 animate-pulse rounded bg-white/10" />
                    </li>
                )}

                {!isLoading && total > 0 && count === 0 && (
                    <li className="rounded-xl px-3 py-6 text-center text-xs text-white/35">No suggestions match &ldquo;{query.trim()}&rdquo;.</li>
                )}

                {!isLoading && total === 0 && (
                    <li className="rounded-xl px-3 py-6 text-center text-xs text-white/35">
                        {status === 'new'
                            ? 'Nothing to suggest yet. Links appear here when devices report their LLDP, CDP or MikroTik neighbours on discovery.'
                            : 'No ignored suggestions.'}
                    </li>
                )}

                {shown.map((s) => (
                    <li key={s.id} className="flex items-center justify-between gap-2 rounded-xl bg-white/[0.02] px-2.5 py-2 ring-1 ring-white/[0.06]">
                        <span className="min-w-0">
                            <span className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-0.5 text-sm">
                                <End end={s.a} />
                                <LinkSimple weight="bold" className="h-3.5 w-3.5 shrink-0 text-white/25" />
                                <End end={s.b} />
                            </span>
                            <span className="block truncate text-xs text-white/40">
                                {protocolLabel[s.protocol]} - seen {relativeTime(s.last_seen_at)}
                            </span>
                        </span>

                        {isAdmin && s.status === 'new' && (
                            <span className="flex shrink-0 items-center gap-1">
                                <button
                                    onClick={() =>
                                        accept.mutate(s.id, {
                                            onError: (e) => pushToast({ title: "Couldn't add the link", detail: errorDetail(e), tone: 'down' }),
                                        })
                                    }
                                    disabled={accept.isPending}
                                    title="Accept -> draw this link"
                                    className="flex items-center gap-1 rounded-lg bg-emerald-500/90 px-2 py-1 text-xs font-semibold text-emerald-950 transition-all duration-300 ease-fluid hover:bg-emerald-400 active:scale-95 disabled:opacity-40"
                                >
                                    <Check weight="bold" className="h-3.5 w-3.5" /> Add
                                </button>
                                <button
                                    onClick={() => ignore.mutate(s.id)}
                                    disabled={ignore.isPending}
                                    title="Ignore"
                                    className="rounded-lg p-1.5 text-white/30 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-rose-400 disabled:opacity-40"
                                >
                                    <Prohibit weight="light" className="h-4 w-4" />
                                </button>
                            </span>
                        )}
                        {isAdmin && s.status === 'ignored' && (
                            <button
                                onClick={() => restore.mutate(s.id)}
                                disabled={restore.isPending}
                                title="Restore -> back to New"
                                className="flex shrink-0 items-center gap-1 rounded-lg px-2 py-1 text-xs text-white/60 ring-1 ring-white/10 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-white/90 disabled:opacity-40"
                            >
                                <ArrowCounterClockwise weight="bold" className="h-3.5 w-3.5" /> Restore
                            </button>
                        )}
                    </li>
                ))}
            </ul>

            {pending && (
                <ConfirmDialog
                    title={pending.action === 'add' ? 'Add links' : 'Ignore suggestions'}
                    icon={pending.action === 'add' ? <CheckCircle weight="light" className="h-5 w-5" /> : <Prohibit weight="light" className="h-5 w-5" />}
                    message={
                        pending.action === 'add'
                            ? `Add ${plural(pending.ids.length, 'link')}${filtering ? ' shown by your search' : ''}? Each becomes a link between its two devices.`
                            : `Ignore ${plural(pending.ids.length, 'suggestion')}${filtering ? ' shown by your search' : ''}? They move to the Ignored list, where each can be restored.`
                    }
                    confirmLabel={pending.action === 'add' ? 'Add' : 'Ignore'}
                    tone={pending.action === 'add' ? 'default' : 'danger'}
                    busy={acceptAll.isPending || ignoreAll.isPending}
                    onClose={() => setPending(null)}
                    onConfirm={() => {
                        const { action, ids } = pending;
                        if (action === 'add') {
                            acceptAll.mutate(ids, {
                                onSuccess: (r) => pushToast({ title: `${plural(r.created, 'link')} added`, tone: 'info' }),
                                onError: (e) => pushToast({ title: "Couldn't add the links", detail: errorDetail(e), tone: 'down' }),
                                onSettled: () => setPending(null),
                            });
                        } else {
                            ignoreAll.mutate(ids, {
                                onSuccess: (r) => pushToast({ title: `${plural(r.ignored, 'suggestion')} ignored`, tone: 'info' }),
                                onError: (e) => pushToast({ title: "Couldn't ignore the suggestions", detail: errorDetail(e), tone: 'down' }),
                                onSettled: () => setPending(null),
                            });
                        }
                    }}
                />
            )}
        </section>
    );
}
