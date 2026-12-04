import { useSyncExternalStore } from 'react';
import type { AlertConditionType } from '../types';
import { ALERT_CONDITIONS } from './alertConditions';

/**
 * Alert sounds: a short sound (and optionally a spoken line and a desktop notification) when a
 * device goes down or comes back, or when an alert fires or resolves. Everything here is
 * per-browser - it's about the speaker in the room, so muting one desk never mutes another.
 *
 * Two contexts share the engine:
 *  - `app`: a signed-in operator, on any page and in wallboard mode. Fed by the live channel
 *    (hooks/useAlertSounds) and configured in Settings > Sounds.
 *  - `shared`: a public wallboard link. Starts silent; its speaker button only turns sound on/off
 *    and mutes, and it always plays the default sounds for devices going down or coming back
 *    (it has no live channel, so PublicWallboard spots the changes between polls).
 *
 * The sounds are synthesised with the Web Audio API, so there are no audio files to ship. A
 * browser won't play sound until the page has had a click/tap/key press, so the engine unlocks
 * itself on the first one and the speaker button shows an amber dot until then.
 *
 * With several My Mate tabs open, only one plays: the first tab to be unlocked takes a Web Lock
 * and holds it until it closes (or signs out), then the next one takes over. Without Web Locks
 * (plain HTTP) every tab plays. Until a tab is unlocked it never plays or speaks (a suspended
 * audio context would otherwise save every sound up and play them all at the first click), though
 * desktop notifications still go.
 */

export type SoundSource = 'devices' | 'alerts';
/** One list for both directions, so anyone can pick whichever sound they like for each. */
export type AlertSound = 'off' | 'alarm' | 'rising' | 'beeps' | 'chime' | 'ding' | 'knock' | 'soft' | 'soft-up';

// "No sound" first, then alphabetical by name. Values stay stable for saved settings ('soft' was
// "Soft chime" before it had an "up" twin).
export const ALERT_SOUNDS: { value: AlertSound; label: string }[] = [
    { value: 'off', label: 'No sound' },
    { value: 'alarm', label: 'Alarm' },
    { value: 'rising', label: 'All clear' },
    { value: 'beeps', label: 'Beeps' },
    { value: 'chime', label: 'Chime' },
    { value: 'ding', label: 'Ding' },
    { value: 'knock', label: 'Knock' },
    { value: 'soft', label: 'Soft chime down' },
    { value: 'soft-up', label: 'Soft chime up' },
];

export interface SoundPrefs {
    enabled: boolean;
    mutedUntil: number; // epoch ms; 0 = not snoozed
    source: SoundSource;
    alertTypes: AlertConditionType[];
    firingSound: AlertSound; // down / firing
    resolvedSound: AlertSound; // back up / resolved
    volume: number; // 0-100, the sounds
    speak: boolean;
    speechVolume: number; // 0-100, the spoken line
    notify: boolean;
}

/** What "Reset to defaults" puts back (not on/off or a snooze - those belong to the speaker button). */
export const SOUND_DEFAULTS = {
    source: 'devices' as SoundSource,
    alertTypes: ['device_down'] as AlertConditionType[],
    firingSound: 'soft' as AlertSound,
    resolvedSound: 'soft-up' as AlertSound,
    volume: 70,
    speechVolume: 80,
};

// Off until someone turns it on with the speaker button: a new feature shouldn't start making noise.
const APP_DEFAULTS: SoundPrefs = { enabled: false, mutedUntil: 0, speak: false, notify: false, ...SOUND_DEFAULTS };
// A shared wallboard link starts silent too.
const SHARED_DEFAULTS: SoundPrefs = { ...APP_DEFAULTS, enabled: false };

export type SoundContext = 'app' | 'shared';
const KEY: Record<SoundContext, string> = { app: 'mymate.alertSounds', shared: 'mymate.alertSounds.wall' };

const clamp = (n: unknown, d: number) => (typeof n === 'number' && Number.isFinite(n) ? Math.min(100, Math.max(0, Math.round(n))) : d);
const oneOf = <T extends string>(v: unknown, opts: { value: T }[], d: T): T => (opts.some((o) => o.value === v) ? (v as T) : d);

function read(ctx: SoundContext): SoundPrefs {
    const d = ctx === 'app' ? APP_DEFAULTS : SHARED_DEFAULTS;
    let raw: Partial<SoundPrefs> = {};
    try {
        raw = JSON.parse(localStorage.getItem(KEY[ctx]) ?? '{}') ?? {};
    } catch {
        /* blocked or corrupt storage: defaults */
    }
    return {
        enabled: typeof raw.enabled === 'boolean' ? raw.enabled : d.enabled,
        mutedUntil: typeof raw.mutedUntil === 'number' ? raw.mutedUntil : 0,
        source: raw.source === 'alerts' ? 'alerts' : 'devices',
        alertTypes: Array.isArray(raw.alertTypes)
            ? raw.alertTypes.filter((t): t is AlertConditionType => ALERT_CONDITIONS.some((o) => o.value === t))
            : [...d.alertTypes],
        firingSound: oneOf(raw.firingSound, ALERT_SOUNDS, d.firingSound),
        resolvedSound: oneOf(raw.resolvedSound, ALERT_SOUNDS, d.resolvedSound),
        volume: clamp(raw.volume, d.volume),
        speak: typeof raw.speak === 'boolean' ? raw.speak : d.speak,
        speechVolume: clamp(raw.speechVolume, d.speechVolume),
        notify: typeof raw.notify === 'boolean' ? raw.notify : d.notify,
    };
}

const prefs: Record<SoundContext, SoundPrefs> = { app: read('app'), shared: read('shared') };
let unlocked = false;
const listeners = new Set<() => void>();
const emit = () => listeners.forEach((l) => l());

function subscribe(l: () => void) {
    listeners.add(l);
    return () => listeners.delete(l);
}

// Another tab changed the settings (or unmuted): follow it, so the tab that plays obeys.
if (typeof window !== 'undefined') {
    window.addEventListener('storage', (e) => {
        if (e.key === KEY.app || e.key === KEY.shared) {
            prefs.app = read('app');
            prefs.shared = read('shared');
            emit();
        }
    });
}

export function setSoundPrefs(ctx: SoundContext, patch: Partial<SoundPrefs>): void {
    prefs[ctx] = { ...prefs[ctx], ...patch };
    try {
        localStorage.setItem(KEY[ctx], JSON.stringify(prefs[ctx]));
    } catch {
        /* kept for this page only */
    }
    emit();
}

export function useSoundPrefs(ctx: SoundContext): SoundPrefs {
    return useSyncExternalStore(subscribe, () => prefs[ctx]);
}

/** The current settings, for event handlers that run outside React. */
export function getSoundPrefsSnapshot(ctx: SoundContext): SoundPrefs {
    return prefs[ctx];
}

/** False until the page has had the click/tap/key press a browser needs before it plays sound. */
export function useAudioUnlocked(): boolean {
    return useSyncExternalStore(subscribe, () => unlocked);
}

/** Muted right now: switched off, or snoozed until a time still ahead. */
export function isSoundMuted(p: SoundPrefs, now = Date.now()): boolean {
    return !p.enabled || p.mutedUntil > now;
}

// --- Synthesis ------------------------------------------------------------------------------

let audioCtx: AudioContext | null = null;
let master: GainNode | null = null;

function audio(): AudioContext | null {
    if (!audioCtx) {
        const Ctor = window.AudioContext ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
        if (!Ctor) return null;
        try {
            audioCtx = new Ctor();
            master = audioCtx.createGain();
            master.connect(audioCtx.destination);
        } catch {
            return null;
        }
    }
    if (audioCtx.state === 'suspended') void audioCtx.resume().catch(() => {});
    return audioCtx;
}

function tone(volume: number, freqs: number[], gap: number, peak: number, type: OscillatorType = 'sine', len = 0.55) {
    const a = audio();
    if (!a || !master) return;
    master.gain.value = volume / 100;
    freqs.forEach((f, i) => {
        const t = a.currentTime + i * gap;
        const o = a.createOscillator();
        const g = a.createGain();
        o.type = type;
        o.frequency.value = f;
        g.gain.setValueAtTime(0.0001, t);
        g.gain.exponentialRampToValueAtTime(peak, t + 0.015);
        g.gain.exponentialRampToValueAtTime(0.0001, t + len);
        o.connect(g).connect(master!);
        o.start(t);
        o.stop(t + len + 0.05);
    });
}

// Peaks are balanced by ear so the sounds come out about equally loud at the same volume.
const SYNTH: Record<AlertSound, (volume: number) => void> = {
    chime: (v) => tone(v, [880, 1318.5], 0.16, 0.36),
    alarm: (v) => tone(v, [987.8, 784, 987.8, 784, 987.8, 784], 0.2, 0.17, 'triangle', 0.19),
    beeps: (v) => tone(v, [1000, 1000, 1000], 0.18, 0.21, 'square', 0.1),
    knock: (v) => tone(v, [196, 196], 0.17, 0.7, 'sine', 0.12),
    off: () => {},
    soft: (v) => tone(v, [659.3, 523.3], 0.14, 0.17),
    'soft-up': (v) => tone(v, [523.3, 659.3], 0.14, 0.17),
    rising: (v) => tone(v, [523.3, 659.3, 784], 0.12, 0.2, 'sine', 0.5),
    ding: (v) => tone(v, [1568], 0, 0.2, 'sine', 1.4),
};

/** Play one sound now (the Sounds tab's pickers and test button use this directly). */
export function playSound(sound: AlertSound, volume: number): void {
    SYNTH[sound](volume);
}

/** Read a line out loud. `queue` waits for anything already being read; otherwise it cuts in. */
export function speakLine(text: string, volume: number, queue = false): void {
    try {
        if (!('speechSynthesis' in window)) return;
        if (!queue) window.speechSynthesis.cancel();
        const u = new SpeechSynthesisUtterance(text);
        u.rate = 1.05;
        u.volume = volume / 100;
        window.speechSynthesis.speak(u);
    } catch {
        /* no speech on this browser */
    }
}

// --- Unlock + one tab only --------------------------------------------------------------------

const hasLocks = typeof navigator !== 'undefined' && !!navigator.locks;
let leader = !hasLocks; // no Web Locks: every tab plays
// Lets go of the lock (or stops waiting for it); null while this tab neither holds nor wants it.
let dropLead: (() => void) | null = null;

function takeLead(ctx: SoundContext) {
    if (!hasLocks || dropLead) return;
    const abort = new AbortController();
    let letGo = () => {};
    const held = new Promise<void>((resolve) => (letGo = resolve));
    dropLead = () => {
        abort.abort(); // still queued: leave the queue
        letGo(); // holding it: hand it to the next tab
        leader = false;
        dropLead = null;
    };
    // Held until the tab closes or signs out; queued tabs get it in turn.
    void navigator.locks
        .request(`mymate-alert-sounds-${ctx}`, { signal: abort.signal }, () => {
            leader = true;
            return held;
        })
        .catch(() => {
            // Aborted on the way out is expected; any other failure falls back to playing here.
            if (!abort.signal.aborted) leader = true;
        });
}

/** Give up playing for the other tabs (sign-out). The page arms itself again when it next mounts. */
export function releaseAlertSounds(): void {
    dropLead?.();
}

/**
 * Arm the engine for this page. Sound can only start inside a user gesture, so the first
 * click/tap/key press resumes the audio context (and primes speech on iOS); that same gesture
 * puts this tab in the queue to be the one that plays. The function it returns disarms it again
 * and lets go of the lock, so another tab can take over.
 */
export function armAlertSounds(ctx: SoundContext): () => void {
    const onGesture = () => {
        if (unlocked) return;
        const a = audio();
        if (a) {
            // A silent blip inside the gesture is what finally unlocks Safari.
            const b = a.createBuffer(1, 1, 22050);
            const s = a.createBufferSource();
            s.buffer = b;
            s.connect(a.destination);
            s.start(0);
        }
        try {
            if (prefs[ctx].speak && 'speechSynthesis' in window) window.speechSynthesis.speak(new SpeechSynthesisUtterance(''));
        } catch {
            /* ignore */
        }
        unlocked = true;
        takeLead(ctx);
        emit();
    };
    // Already unlocked (armed again after a sign-out and back in): no gesture needed to queue.
    if (unlocked) takeLead(ctx);
    const opts = { capture: true } as const;
    window.addEventListener('pointerdown', onGesture, opts);
    window.addEventListener('keydown', onGesture, opts);
    window.addEventListener('touchend', onGesture, opts);
    return () => {
        window.removeEventListener('pointerdown', onGesture, opts);
        window.removeEventListener('keydown', onGesture, opts);
        window.removeEventListener('touchend', onGesture, opts);
        releaseAlertSounds();
    };
}

// --- Announcing -----------------------------------------------------------------------------

/**
 * A burst: the first change in a direction plays its sound at once; more in that direction within
 * this long (fixed from the first, not extended by later ones) make no sound of their own. They're
 * counted into the spoken line at the end of the burst and into its desktop notification.
 */
export const SOUND_BURST_MS = 3000;
/** The longest sound lasts about this long: a second sound waits this long after the first. */
const SOUND_GAP_MS = 1300;

export interface SoundEvent {
    dir: 'down' | 'up';
    /** Spoken and notified when it's the only one in its burst: "edge-gw-01 is down". */
    line: string;
    /** What a burst of several is made of, for "25 devices down" / "3 alerts firing". */
    noun: 'device' | 'alert';
}

// `audible`: the page was unlocked when the burst began, so it played a sound and may speak.
type Burst = { events: SoundEvent[]; until: number; audible: boolean };
const bursts: Record<SoundContext, { down: Burst | null; up: Burst | null; nextSoundAt: number }> = {
    app: { down: null, up: null, nextSoundAt: 0 },
    shared: { down: null, up: null, nextSoundAt: 0 },
};

function summary(events: SoundEvent[], dir: 'down' | 'up'): string {
    if (events.length === 1) return events[0].line;
    const alerts = events.every((e) => e.noun === 'alert');
    if (alerts) return `${events.length} alerts ${dir === 'down' ? 'firing' : 'resolved'}`;
    return `${events.length} ${dir === 'down' ? 'devices down' : 'back up'}`;
}

/** The burst's desktop notification: the first change at once, then the same one updated with the count. */
function notify(dir: 'down' | 'up', events: SoundEvent[]): void {
    if (typeof Notification === 'undefined' || Notification.permission !== 'granted') return;
    const names = events.slice(0, 3).map((e) => e.line);
    const more = events.length - names.length;
    try {
        const n = new Notification(summary(events, dir), {
            body: events.length === 1 ? 'My Mate' : names.join('\n') + (more > 0 ? `\nand ${more} more` : ''),
            tag: `mymate-alert-sounds-${dir}`, // the same tag replaces it in place, quietly
        });
        n.onclick = () => {
            window.focus();
            n.close();
        };
    } catch {
        /* some browsers only allow notifications from a service worker */
    }
}

/** The end of a burst: its spoken line, now that the sound has played and the count is known. */
function endBurst(ctx: SoundContext, dir: 'down' | 'up', b: Burst): void {
    const state = bursts[ctx];
    if (state[dir] === b) state[dir] = null;
    const p = prefs[ctx];
    if (ctx === 'shared' || !b.audible || !leader || isSoundMuted(p) || !p.speak) return;
    // Spoken lines queue behind each other, so a down and an up ending together are both read.
    speakLine(summary(b.events, dir), p.speechVolume, true);
}

/** A change to announce. Callers decide what counts (source, alert types, real flips). */
export function announce(ctx: SoundContext, e: SoundEvent): void {
    const p = prefs[ctx];
    if (!leader || isSoundMuted(p)) return;
    // A shared wallboard always plays the defaults and never speaks or notifies.
    const shared = ctx === 'shared';
    const sound = shared ? (e.dir === 'down' ? SOUND_DEFAULTS.firingSound : SOUND_DEFAULTS.resolvedSound) : e.dir === 'down' ? p.firingSound : p.resolvedSound;
    // "No sound" for a direction keeps that direction quiet: no sound, no spoken line, no notification.
    if (sound === 'off') return;
    // Not unlocked yet: no sound or speech (they'd queue up on the suspended audio context and all
    // play at the first click), only the desktop notification, which a shared wallboard never shows.
    if (!unlocked && (shared || !p.notify)) return;

    const state = bursts[ctx];
    const now = Date.now();
    const current = state[e.dir];
    if (current && now < current.until) {
        current.events.push(e);
        if (!shared && p.notify) notify(e.dir, current.events);
        return;
    }

    const b: Burst = { events: [e], until: now + SOUND_BURST_MS, audible: unlocked };
    state[e.dir] = b;
    if (b.audible) {
        // Never on top of the other direction's sound: wait out the rest of its gap.
        const at = Math.max(now, state.nextSoundAt);
        state.nextSoundAt = at + SOUND_GAP_MS;
        const volume = shared ? SOUND_DEFAULTS.volume : p.volume;
        if (at > now) setTimeout(() => playSound(sound, volume), at - now);
        else playSound(sound, volume);
    }
    if (!shared && p.notify) notify(e.dir, b.events);
    setTimeout(() => endBurst(ctx, e.dir, b), SOUND_BURST_MS);
}

/** Ask for desktop notification permission. Resolves to whether they're allowed. */
export async function requestNotifyPermission(): Promise<boolean> {
    if (typeof Notification === 'undefined') return false;
    if (Notification.permission === 'granted') return true;
    try {
        return (await Notification.requestPermission()) === 'granted';
    } catch {
        return false;
    }
}
