import type { DeviceStatus } from '../types';
import { pausedTitle } from '../lib/paused';

// Status as colour + glow. Colour is never the only signal (paired with labels elsewhere)
// per the accessibility rule, but the glow gives a premium, glanceable NOC feel.
const styles: Record<DeviceStatus, string> = {
    up: 'bg-emerald-400 shadow-[0_0_8px_2px_rgba(52,211,153,0.55)]',
    down: 'bg-rose-500 shadow-[0_0_8px_2px_rgba(244,63,94,0.55)]',
    unknown: 'bg-zinc-600',
};

/**
 * A device's status dot. A paused device (polling off) gets a struck-through slate dot instead of
 * its status colour: that status is a frozen leftover, not a reading. The slash is the shape cue,
 * so paused never relies on colour alone; the hover text gives the date and the last-seen status.
 */
export function StatusDot({
    status,
    paused = false,
    pausedAt,
    className = '',
}: {
    status: DeviceStatus;
    paused?: boolean;
    pausedAt?: string | null;
    className?: string;
}) {
    if (paused) {
        const title = pausedTitle(status, pausedAt);
        return (
            <svg viewBox="0 0 10 10" role="img" aria-label={title} className={`inline-block h-2.5 w-2.5 shrink-0 ${className}`}>
                <title>{title}</title>
                <circle cx="5" cy="5" r="4.4" fill="#334155" />
                <line x1="2" y1="8" x2="8" y2="2" stroke="#cbd5e1" strokeWidth="1.2" strokeLinecap="round" />
            </svg>
        );
    }
    return (
        <span className={`inline-block h-2 w-2 shrink-0 rounded-full ${styles[status] ?? styles.unknown} ${className}`} />
    );
}
