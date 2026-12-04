import { clearDeviceAttributeClip } from './deviceAttributeClipboard';
import { clearMapClipboard } from './mapClipboard';

/**
 * The map's clipboards (copied notes, a copied device attribute) live in localStorage, which
 * outlasts a sign-in. So nothing one operator copied can be pasted by the next person to use the
 * browser, they're emptied on sign-out, and when someone other than whoever last used them signs in
 * (a session that simply expired never reaches the sign-out).
 */
const OWNER_KEY = 'mymate.clipboard.owner.v1';

export function clearClipboards(): void {
    clearMapClipboard();
    clearDeviceAttributeClip();
}

/** Call with the signed-in user's id: if the clipboards were last someone else's, empty them. */
export function claimClipboards(userId: number): void {
    try {
        if (window.localStorage.getItem(OWNER_KEY) === String(userId)) return;
        clearClipboards();
        window.localStorage.setItem(OWNER_KEY, String(userId));
    } catch {
        // Storage off: the clipboards only ever lived in this tab's memory.
        clearClipboards();
    }
}
