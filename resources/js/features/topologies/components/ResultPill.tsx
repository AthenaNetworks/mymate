import { Check, EyeSlash, Flag, Minus, TreeStructure, UserCheck, WarningCircle, X, type Icon } from '@phosphor-icons/react';
import type { CheckedDevice, CheckResult, Counts } from '../api/topologies';
import { downLegs, extraLinks, resultLabel } from '../lib/tree';

const LOOK: Record<CheckResult, { icon: Icon; tint: string }> = {
    top: { icon: TreeStructure, tint: 'bg-white/[0.06] text-white/70' },
    verified: { icon: Check, tint: 'bg-emerald-500/15 text-emerald-300' },
    wrong: { icon: X, tint: 'bg-rose-500/15 text-rose-300' },
    incomplete: { icon: WarningCircle, tint: 'bg-amber-500/15 text-amber-300' },
    unverified: { icon: Minus, tint: 'bg-white/[0.06] text-white/70' },
    confirmed: { icon: UserCheck, tint: 'bg-sky-500/15 text-sky-300' },
    intended: { icon: Flag, tint: 'bg-sky-500/15 text-sky-300' },
    dismissed: { icon: EyeSlash, tint: 'bg-white/[0.06] text-white/70' },
};

function Pill({ result, children }: { result: CheckResult; children: React.ReactNode }) {
    const { icon: Icon, tint } = LOOK[result];
    return (
        <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full py-0.5 pl-2 pr-2.5 text-xs font-semibold ${tint}`}>
            <Icon weight="bold" className="h-3 w-3" aria-hidden="true" />
            {children}
        </span>
    );
}

export function ResultPill({ device }: { device: Pick<CheckedDevice, 'result' | 'problems'> }) {
    return <Pill result={device.result}>{resultLabel(device)}</Pill>;
}

/** A whole line over a broken one: a good link, and one that's missing something. */
export function ExtraIcon({ className = 'h-3 w-3', label }: { className?: string; label?: string }) {
    return (
        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" className={`shrink-0 ${className}`} {...(label ? { role: 'img', 'aria-label': label } : { 'aria-hidden': true })}>
            <path d="M3 5h10M3 11h3M9.5 11h.5M13 11h0" />
        </svg>
    );
}

function ExtraPill({ children }: { children: React.ReactNode }) {
    return (
        <span className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full py-0.5 pl-2 pr-2.5 text-xs font-semibold text-amber-300 ring-1 ring-inset ring-amber-400/45">
            <ExtraIcon /> {children}
        </span>
    );
}

/** The result, and a tag for extra links and for an MLAG leg that's down: those don't change the result. */
export function ResultPills({ device }: { device: CheckedDevice }) {
    const n = extraLinks(device).length;
    const down = downLegs(device);
    return (
        <span className="flex flex-wrap gap-1.5">
            <ResultPill device={device} />
            {n > 0 && <ExtraPill>{n === 1 ? 'Extra link' : `${n} extra links`}</ExtraPill>}
            {down.length > 0 && (
                <span className="inline-flex items-center gap-1.5 whitespace-nowrap rounded-full py-0.5 pl-2 pr-2.5 text-xs font-semibold text-amber-300 ring-1 ring-inset ring-amber-400/45" title={down.map((l) => `${l.device.name} ${l.port}`).join(', ')}>
                    <WarningCircle weight="bold" className="h-3 w-3" aria-hidden="true" /> {down.length > 1 ? 'Both legs down' : 'MLAG leg down'}
                </span>
            )}
        </span>
    );
}

export function CountPills({ counts, extra }: { counts: Counts; extra: number }) {
    return (
        <div className="flex flex-wrap items-center gap-2">
            <Pill result="verified">{counts.verified} verified</Pill>
            <Pill result="wrong">{counts.wrong} wrong</Pill>
            <Pill result="incomplete">{counts.incomplete} incomplete</Pill>
            <Pill result="unverified">{counts.unverified} can't verify</Pill>
            {counts.settled > 0 && <Pill result="confirmed">{counts.settled} settled by hand</Pill>}
            {extra > 0 && (
                <>
                    <span className="mx-1 h-4 w-px bg-white/15" aria-hidden="true" />
                    <ExtraPill>{extra} extra {extra === 1 ? 'link' : 'links'}</ExtraPill>
                </>
            )}
        </div>
    );
}
