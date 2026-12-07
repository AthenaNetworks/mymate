import { useEffect, useMemo, type Dispatch, type SetStateAction } from 'react';
import { ArrowsInLineHorizontal, ArrowCounterClockwise, DownloadSimple, LinkSimple, Copy } from '@phosphor-icons/react';
import { ToolCard, inputCls, ctrlBtn, th, td } from './shared';
import { copyText } from '../../../lib/copyText';
import { pushToast } from '../../../lib/toast';
import {
    LEAF,
    formatCidr,
    formatCount,
    joinAt,
    parseCidr,
    planCsv,
    planFromUrl,
    planMarkdown,
    planRows,
    planUrl,
    setNote,
    splitAt,
    splitBlock,
    subnetInfo,
    treeDepth,
    type Net,
    type PlanNode,
} from '../lib/subnet';

// The plan is only valid for the network it was made from; typing a different one starts afresh.
type Plan = { root: string; tree: PlanNode };

/** The calculator's state, held by the Tools page so the plan survives switching to another tool. */
export type CalcState = { input: string; plan: Plan };

/** The state a link or bookmark opens with. */
export function calcStateFromUrl(): CalcState {
    const initial = planFromUrl(window.location.search, window.location.hash);
    const r = rootOf(initial.input);
    return { input: initial.input, plan: { root: r ? formatCidr(r) : '', tree: initial.tree } };
}

/** The address for a calculator state, eg to restore it when its tab is opened again. */
export function calcUrl({ input, plan }: CalcState): string {
    const root = rootOf(input);
    return planUrl(input, root, root && plan.root === formatCidr(root) ? plan.tree : LEAF);
}

function rootOf(input: string): Net | null {
    const r = input.trim() ? parseCidr(input) : null;
    return r?.ok && !r.hostBitsSet ? r.net : null;
}

function download(text: string, filename: string, type: string): void {
    const url = URL.createObjectURL(new Blob([text], { type }));
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
}

// Join cells get a slightly stronger tint the deeper they sit, so the nesting reads at a glance.
const JOIN_TINTS = ['bg-emerald-500/[0.05]', 'bg-emerald-500/[0.08]', 'bg-emerald-500/[0.11]', 'bg-emerald-500/[0.14]'];

/**
 * Visual subnet calculator: start from a network, split rows into halves and join them back,
 * with a note per row. All client-side; the plan rides in the page address's fragment so a link
 * or a bookmark reopens it (there's no saving - this is a calculator, not IPAM).
 */
export function SubnetCalculator({ state, onChange }: { state: CalcState; onChange: Dispatch<SetStateAction<CalcState>> }) {
    const { input, plan } = state;
    const setInput = (v: string) => onChange((s) => ({ ...s, input: v }));
    const setPlan = (p: Plan) => onChange((s) => ({ ...s, plan: p }));

    const parsed = useMemo(() => (input.trim() ? parseCidr(input) : null), [input]);
    const root = parsed?.ok && !parsed.hostBitsSet ? parsed.net : null;
    const rootKey = root ? formatCidr(root) : '';
    const tree = plan.root === rootKey ? plan.tree : LEAF;
    const rows = useMemo(() => (root ? planRows(root, tree) : []), [root, tree]);
    const depth = treeDepth(tree);
    const v4 = root?.family === 4;

    const edit = (fn: (t: PlanNode) => PlanNode) => {
        if (root) setPlan({ root: rootKey, tree: fn(tree) });
    };

    // Mirror the plan into the address (replace, not push: every keystroke isn't a Back step).
    // Debounced, as browsers throttle rapid history writes.
    useEffect(() => {
        const id = window.setTimeout(() => {
            try {
                window.history.replaceState(window.history.state, '', planUrl(input, root, tree));
            } catch {
                /* throttled or no history API: the link just lags a little */
            }
        }, 300);
        return () => window.clearTimeout(id);
    }, [input, root, tree]);

    const copy = async (text: string, what: string) => {
        pushToast((await copyText(text)) ? { title: `Copied ${what}`, tone: 'info' } : { title: `Couldn't copy the ${what}`, tone: 'down' });
    };

    const summary = parsed?.ok ? subnetInfo(parsed.net) : null;
    const fileBase = root ? `subnets-${formatCidr(root).replace(/[/:]/g, '_')}` : 'subnets';

    return (
        <ToolCard
            title="Subnet calculator"
            description="Split a network into subnets and join them back, in the browser. The plan is kept in the page address, so a link or bookmark reopens it."
        >
            <div className="max-w-md">
                <label className="mb-1 block text-[10px] uppercase tracking-[0.16em] text-white/35">Network</label>
                <input
                    className={inputCls}
                    placeholder="192.168.10.0/24  or  2001:db8::/48"
                    value={input}
                    onChange={(e) => setInput(e.target.value)}
                    spellCheck={false}
                    autoComplete="off"
                />
            </div>

            {parsed && !parsed.ok && <p className="mt-2 text-xs text-rose-300/90">{parsed.error}</p>}

            {parsed?.ok && parsed.hostBitsSet && (
                <div className="mt-3 flex flex-wrap items-center gap-2 rounded-xl bg-amber-500/10 px-3 py-2.5 text-xs text-amber-100 ring-1 ring-amber-400/20">
                    <span>
                        {input.trim()} has host bits set; its network is <span className="font-mono">{formatCidr(parsed.net)}</span>.
                    </span>
                    <button className={ctrlBtn} onClick={() => setInput(formatCidr(parsed.net))}>
                        Use {formatCidr(parsed.net)}
                    </button>
                </div>
            )}

            {summary && (
                <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-white/50">
                    <span className="inline-flex rounded-full bg-white/[0.04] px-2.5 py-1 text-[10px] font-semibold uppercase tracking-wide text-white/50 ring-1 ring-white/10">
                        IPv{parsed?.ok ? parsed.net.family : ''}
                    </span>
                    <span className="font-mono text-white/80">{summary.cidr}</span>
                    {summary.mask && (
                        <span>
                            mask <span className="font-mono text-white/70">{summary.mask}</span>
                        </span>
                    )}
                    {summary.wildcard && (
                        <span>
                            wildcard <span className="font-mono text-white/70">{summary.wildcard}</span>
                        </span>
                    )}
                    <span>
                        <span className="font-mono text-white/70">{formatCount(summary.addresses)}</span> addresses
                    </span>
                </div>
            )}

            {root && (
                <>
                    <div className="mt-4 flex flex-wrap items-center gap-2">
                        <span className="mr-auto text-xs text-white/40">
                            {rows.length} {rows.length === 1 ? 'subnet' : 'subnets'}
                        </span>
                        {depth > 0 && (
                            <button className={ctrlBtn} onClick={() => edit((t) => joinAt(t, ''))} title={`Join everything back into ${rootKey}`}>
                                <ArrowCounterClockwise weight="light" className="h-3.5 w-3.5" /> Reset
                            </button>
                        )}
                        <button className={ctrlBtn} onClick={() => copy(window.location.origin + planUrl(input, root, tree), 'link')}>
                            <LinkSimple weight="light" className="h-3.5 w-3.5" /> Copy link
                        </button>
                        <button className={ctrlBtn} onClick={() => copy(planMarkdown(root, tree), 'table')} title="Copy as a Markdown table">
                            <Copy weight="light" className="h-3.5 w-3.5" /> Copy Markdown
                        </button>
                        <button className={ctrlBtn} onClick={() => download(planCsv(root, tree), `${fileBase}.csv`, 'text/csv;charset=utf-8')}>
                            <DownloadSimple weight="light" className="h-3.5 w-3.5" /> CSV
                        </button>
                    </div>

                    <div className="mt-2 overflow-x-auto rounded-xl ring-1 ring-white/[0.06]">
                        <table className="w-full border-collapse">
                            <thead className="bg-white/[0.02]">
                                <tr>
                                    <th className={th}>Subnet</th>
                                    {v4 && <th className={th}>Netmask</th>}
                                    <th className={th}>Network</th>
                                    {v4 && <th className={th}>Broadcast</th>}
                                    <th className={th}>{v4 ? 'First usable' : 'First'}</th>
                                    <th className={th}>{v4 ? 'Last usable' : 'Last'}</th>
                                    <th className={`${th} text-right`}>Addresses</th>
                                    {v4 && <th className={`${th} text-right`}>Hosts</th>}
                                    <th className={th}>Note</th>
                                    <th className={th}>Split</th>
                                    {depth > 0 && (
                                        <th className={th} colSpan={depth}>
                                            Join
                                        </th>
                                    )}
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => {
                                    const info = subnetInfo(r.net);
                                    const blocked = splitBlock(root, tree, r.path);
                                    return (
                                        <tr key={r.path} className="border-t border-white/[0.05] hover:bg-white/[0.02]">
                                            <td className={`${td} text-white/90`} style={{ paddingLeft: `${0.75 + Math.min(r.depth, 16) * 0.5}rem` }}>
                                                {info.cidr}
                                            </td>
                                            {v4 && <td className={`${td} text-white/60`}>{info.mask}</td>}
                                            <td className={`${td} text-white/60`}>{info.network}</td>
                                            {v4 && <td className={`${td} text-white/60`}>{info.broadcast ?? '-'}</td>}
                                            <td className={`${td} text-white/70`}>{info.first}</td>
                                            <td className={`${td} text-white/70`}>{info.last}</td>
                                            <td className={`${td} text-right text-white/60`}>{formatCount(info.addresses)}</td>
                                            {v4 && <td className={`${td} text-right text-white/60`}>{formatCount(info.hosts)}</td>}
                                            <td className="px-2 py-1">
                                                <input
                                                    className="w-40 min-w-0 rounded-md bg-transparent px-2 py-1 text-xs text-white/80 placeholder-white/20 ring-1 ring-transparent transition-colors duration-200 hover:ring-white/10 focus:outline-none focus:ring-emerald-400/40"
                                                    placeholder="Note"
                                                    aria-label={`Note for ${info.cidr}`}
                                                    value={r.note}
                                                    maxLength={200}
                                                    onChange={(e) => edit((t) => setNote(t, r.path, e.target.value))}
                                                />
                                            </td>
                                            <td className="px-2 py-1">
                                                <button
                                                    className="inline-flex items-center gap-1 rounded-md px-2 py-1 font-mono text-xs text-emerald-300/80 ring-1 ring-white/10 transition-colors duration-200 hover:bg-emerald-500/10 hover:text-emerald-200 disabled:cursor-not-allowed disabled:text-white/25 disabled:hover:bg-transparent"
                                                    disabled={!!blocked}
                                                    title={blocked ?? `Split into two /${r.net.prefix + 1}s`}
                                                    onClick={() => edit((t) => splitAt(root, t, r.path))}
                                                >
                                                    /{r.net.prefix + 1}
                                                </button>
                                            </td>
                                            {/* Join columns, deepest first: each split shows as one cell spanning the
                                                rows it became, so the nesting reads as brackets. A row that stops short
                                                of the deepest level fills the gap. */}
                                            {r.depth < depth && <td colSpan={depth - r.depth} />}
                                            {[...r.joins].reverse().map((j) => (
                                                <td
                                                    key={j.path}
                                                    rowSpan={j.rowspan}
                                                    className={`border-l border-white/[0.06] p-0 align-middle ${JOIN_TINTS[Math.min(j.path.length, JOIN_TINTS.length - 1)]}`}
                                                >
                                                    <button
                                                        className="flex h-full min-h-[2.25rem] w-full items-center justify-center px-1.5 font-mono text-[11px] text-white/55 transition-colors duration-200 hover:bg-emerald-500/20 hover:text-white"
                                                        title={`Join back into ${formatCidr({ ...r.net, prefix: j.prefix })}`}
                                                        onClick={() => edit((t) => joinAt(t, j.path))}
                                                    >
                                                        <ArrowsInLineHorizontal weight="light" className="mr-0.5 h-3 w-3 shrink-0 rotate-90" />/{j.prefix}
                                                    </button>
                                                </td>
                                            ))}
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    {!v4 && <p className="mt-2 text-[11px] text-white/30">IPv6 has no broadcast address; every address in a prefix is counted.</p>}
                    {v4 && <p className="mt-2 text-[11px] text-white/30">A /31 counts both addresses as usable (point-to-point, RFC 3021); a /32 is a single host.</p>}
                </>
            )}

            {!parsed && <p className="mt-3 text-xs text-white/40">Enter a network with a prefix, e.g. 10.0.0.0/16 or 2001:db8::/48.</p>}
        </ToolCard>
    );
}
