import { useEffect } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useIsAdmin } from '../../auth/api/auth';
import { relativeTime } from '../../../lib/relativeTime';
import { pushToast } from '../../../lib/toast';
import { useLatestSyslogAt, useSyslogSetup } from '../api/syslog';
import type { Device } from '../../../types';

const STATE: Record<string, { label: string; dot: string }> = {
    pending: { label: 'Setting up…', dot: 'bg-sky-400 animate-pulse' },
    configured: { label: 'Sending syslog to My Mate', dot: 'bg-emerald-400' },
    failed: { label: 'Setup failed', dot: 'bg-rose-400' },
};

/**
 * The device's automatic syslog setup (FR-43), above its Syslog tab: what My Mate last did on the
 * router, and Enable / Disable for admins. While a setup is queued it re-reads the device every
 * few seconds until the job has recorded its result.
 */
export function DeviceSyslogSetup({ device }: { device: Device }) {
    const { data: lastMessageAt } = useLatestSyslogAt(device.id);
    const isAdmin = useIsAdmin();
    const qc = useQueryClient();
    const setup = useSyslogSetup();
    const status = device.syslog_setup_status ?? null;
    const state = status ? STATE[status] : null;

    useEffect(() => {
        if (status !== 'pending') return;
        const t = setInterval(() => void qc.invalidateQueries({ queryKey: ['devices', 'detail', device.id] }), 3000);
        return () => clearInterval(t);
    }, [status, device.id, qc]);

    const run = (action: 'enable' | 'disable') =>
        setup.mutate(
            { deviceIds: [device.id], action },
            {
                onSuccess: (r) => {
                    if (r.skipped.length > 0) pushToast({ title: action === 'enable' ? "Can't set up syslog here" : "Can't remove syslog here", detail: r.skipped[0].reason, tone: 'down' }, 10000);
                },
                onError: () => pushToast({ title: 'Request failed', tone: 'down' }),
            },
        );

    const btn = 'rounded-full px-3 py-1 text-xs font-medium ring-1 transition disabled:opacity-50';

    return (
        <div className="mb-4 flex flex-wrap items-start justify-between gap-3 rounded-2xl bg-white/[0.02] px-4 py-3 ring-1 ring-white/[0.06]">
            <div className="min-w-0 flex-1">
                <p className="flex items-center gap-2 text-sm font-medium text-white/85">
                    <span className={`h-2 w-2 shrink-0 rounded-full ${state?.dot ?? 'bg-white/25'}`} aria-hidden="true" />
                    {state?.label ?? 'Syslog not set up by My Mate'}
                    {device.syslog_setup_at && status !== 'pending' && <span className="text-xs font-normal text-white/35">· {relativeTime(device.syslog_setup_at)}</span>}
                </p>
                <p className="mt-1 text-xs text-white/45">
                    {device.syslog_setup_message ??
                        (status === null
                            ? 'A device only sends syslog once its logging points here. For a MikroTik, My Mate can do that over the RouterOS API.'
                            : '')}
                </p>
                <p className="mt-1 text-xs text-white/35">{lastMessageAt ? `Last message ${relativeTime(lastMessageAt)}.` : 'No messages from this device yet.'}</p>
            </div>
            {isAdmin && (
                <div className="flex shrink-0 items-center gap-2">
                    <button
                        onClick={() => run('enable')}
                        disabled={setup.isPending || status === 'pending'}
                        className={`${btn} bg-emerald-500/15 text-emerald-200 ring-emerald-400/25 hover:bg-emerald-500/25`}
                        title="Point this router's logging at My Mate over the RouterOS API"
                    >
                        {status === 'configured' ? 'Re-apply' : 'Enable syslog'}
                    </button>
                    {(status === 'configured' || status === 'failed') && (
                        <button
                            onClick={() => run('disable')}
                            disabled={setup.isPending}
                            className={`${btn} bg-white/5 text-white/60 ring-white/10 hover:text-rose-200`}
                            title="Remove only the logging My Mate added"
                        >
                            Disable
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}
