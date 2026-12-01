/**
 * Copy text to the clipboard. The Clipboard API only exists on a secure page (HTTPS or
 * localhost), so an install opened over plain HTTP falls back to the older select-and-copy
 * through a hidden textarea. Resolves false when neither worked, so the caller can show the
 * text for copying by hand.
 */
export async function copyText(text: string): Promise<boolean> {
    if (navigator.clipboard && window.isSecureContext) {
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch {
            // denied (eg no user gesture) - try the fallback below
        }
    }

    const area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    // Off screen, and 16px so iOS doesn't zoom the page to focus it.
    area.style.cssText = 'position:fixed;top:0;left:-9999px;opacity:0;font-size:16px';
    document.body.appendChild(area);
    try {
        area.select();
        area.setSelectionRange(0, text.length);
        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        area.remove();
    }
}
