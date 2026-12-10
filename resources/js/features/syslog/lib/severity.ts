/**
 * Syslog severities and facilities (RFC 5424 section 6.2.1). Severity is always shown as its name
 * next to the colour, never colour alone (tech-standards sec 12).
 */
export const SEVERITIES: { value: number; name: string; label: string; cls: string }[] = [
    { value: 0, name: 'emerg', label: 'Emergency', cls: 'bg-rose-500/20 text-rose-200 ring-rose-400/40' },
    { value: 1, name: 'alert', label: 'Alert', cls: 'bg-rose-500/20 text-rose-200 ring-rose-400/40' },
    { value: 2, name: 'crit', label: 'Critical', cls: 'bg-rose-500/15 text-rose-300 ring-rose-400/30' },
    { value: 3, name: 'err', label: 'Error', cls: 'bg-orange-500/15 text-orange-300 ring-orange-400/30' },
    { value: 4, name: 'warning', label: 'Warning', cls: 'bg-amber-500/15 text-amber-300 ring-amber-400/30' },
    { value: 5, name: 'notice', label: 'Notice', cls: 'bg-sky-500/10 text-sky-300 ring-sky-400/25' },
    { value: 6, name: 'info', label: 'Info', cls: 'bg-white/[0.05] text-white/60 ring-white/10' },
    { value: 7, name: 'debug', label: 'Debug', cls: 'bg-white/[0.03] text-white/40 ring-white/[0.08]' },
];

export const FACILITIES = [
    'kern', 'user', 'mail', 'daemon', 'auth', 'syslog', 'lpr', 'news', 'uucp', 'cron', 'authpriv', 'ftp',
    'ntp', 'security', 'console', 'solaris-cron', 'local0', 'local1', 'local2', 'local3', 'local4', 'local5', 'local6', 'local7',
];

export function severityOf(value: number) {
    return SEVERITIES[value] ?? SEVERITIES[5];
}

export function facilityName(value: number): string {
    return FACILITIES[value] ?? String(value);
}
