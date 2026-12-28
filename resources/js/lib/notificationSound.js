/**
 * Shared unlocked Web Audio notification chime + cross-tab / cross-component
 * deduplication so new customer messages and alerts play cleanly from ANY page
 * (Dashboard, Settings, Orders, POS, Inbox) — never blocked by suspended
 * AudioContext and never double-played across tabs or AppLayout + Inbox.
 */

let sharedCtx = null;
let unlockBound = false;
let bc = null;
const memoryClaimedNotifs = new Set();

/**
 * True when the user actively has this browser tab visible and focused.
 * Used to guarantee strict mutual exclusion:
 *   - Active browser tab -> in-app toast ONLY (no OS/browser notification)
 *   - Hidden/unfocused browser -> OS/browser notification ONLY (no in-app toast)
 */
export function isBrowserActive() {
    if (typeof document === 'undefined') return true;
    if (document.hidden || document.visibilityState === 'hidden') return false;
    if (typeof document.hasFocus === 'function') {
        try {
            return document.hasFocus();
        } catch {
            return true;
        }
    }
    return true;
}

/**
 * Atomically claim a visual notification dedupe key across AppLayout, Inbox,
 * and multiple open browser tabs so a single incoming message NEVER triggers
 * two toasts or two browser notifications.
 */
export function claimNotificationKey(key) {
    if (!key) return true;
    if (memoryClaimedNotifs.has(key)) return false;
    memoryClaimedNotifs.add(key);
    const storageKey = `scalenow_notified_${key}`;
    try {
        if (typeof localStorage !== 'undefined') {
            if (localStorage.getItem(storageKey)) return false;
            localStorage.setItem(storageKey, String(Date.now()));
        }
    } catch {
        // Storage unavailable -> memory set still dedupes within tab
    }
    return true;
}

/**
 * Dispatch a single incoming-message notification with strict mutual exclusion:
 *   - Browser open & focused -> in-app toast ONLY
 *   - Browser hidden / unfocused -> Browser Notification ONLY
 */
export function notifyIncomingMessage({ id, title, body, onToast }) {
    const key = id ? `msg:${id}` : '';
    if (key && !claimNotificationKey(key)) return false;
    if (!key || claimSoundKey(key)) {
        playNotificationChime();
    }
    if (isBrowserActive()) {
        if (typeof onToast === 'function') onToast();
        return true;
    }
    if (typeof Notification !== 'undefined' && Notification.permission === 'granted') {
        try {
            new Notification(title || 'New message', {
                body: body || 'New message',
                tag: id ? `scalenow-msg-${id}` : undefined,
            });
        } catch {}
    }
    return true;
}

function getChannel() {
    if (bc) return bc;
    try {
        if (typeof BroadcastChannel !== 'undefined') {
            bc = new BroadcastChannel('scalenow-notify-sound');
            if (typeof bc.unref === 'function') {
                bc.unref();
            }
        }
    } catch {
        bc = null;
    }
    return bc;
}

export function closeNotificationChannel() {
    if (bc) {
        try { bc.close(); } catch {}
        bc = null;
    }
}

function getCtx() {
    if (typeof window === 'undefined') return null;
    const AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) return null;
    if (!sharedCtx || sharedCtx.state === 'closed') {
        try {
            sharedCtx = new AudioCtx();
        } catch {
            return null;
        }
    }
    return sharedCtx;
}

export function initAudioUnlock() {
    if (unlockBound || typeof window === 'undefined') return;
    unlockBound = true;
    const unlock = () => {
        const ctx = getCtx();
        if (ctx && ctx.state === 'suspended') {
            ctx.resume().catch(() => {});
        }
    };
    window.addEventListener('pointerdown', unlock, { passive: true });
    window.addEventListener('keydown', unlock, { passive: true });
    window.addEventListener('touchstart', unlock, { passive: true });
}

export function isSoundEnabled() {
    try {
        return typeof localStorage === 'undefined' || localStorage.getItem('scalenow_inbox_sound') !== '0';
    } catch {
        return true;
    }
}

export function setSoundEnabled(enabled) {
    try {
        if (typeof localStorage !== 'undefined') {
            localStorage.setItem('scalenow_inbox_sound', enabled ? '1' : '0');
        }
    } catch {}
}

/**
 * Atomically claim a dedupe key (e.g. "msg:265" or "notif:885") so AppLayout,
 * Inbox, and multiple open browser tabs play the chime at most ONCE per event.
 */
export function claimSoundKey(key) {
    if (!key) return true;
    const storageKey = `scalenow_played_${key}`;
    try {
        if (typeof localStorage !== 'undefined') {
            if (localStorage.getItem(storageKey)) return false;
            localStorage.setItem(storageKey, String(Date.now()));
        }
        const ch = getChannel();
        if (ch) ch.postMessage({ played: key });
    } catch {
        // Storage unavailable -> still allow chime
    }
    return true;
}

/**
 * Play a crisp, clearly audible two-tone notification chime (G5 -> C6).
 * Safe against browser autoplay restrictions; unlocks automatically after
 * the first click/keypress anywhere on the site.
 */
export function playNotificationChime(force = false) {
    if (!force && !isSoundEnabled()) return false;
    const ctx = getCtx();
    if (!ctx) return false;

    const trigger = () => {
        try {
            const now = ctx.currentTime;
            // Tone 1: G5 (784 Hz)
            const osc1 = ctx.createOscillator();
            const gain1 = ctx.createGain();
            osc1.type = 'sine';
            osc1.frequency.setValueAtTime(784, now);
            gain1.gain.setValueAtTime(0.001, now);
            gain1.gain.linearRampToValueAtTime(0.22, now + 0.015);
            gain1.gain.exponentialRampToValueAtTime(0.001, now + 0.16);
            osc1.connect(gain1);
            gain1.connect(ctx.destination);
            osc1.start(now);
            osc1.stop(now + 0.17);

            // Tone 2: C6 (1046.5 Hz)
            const osc2 = ctx.createOscillator();
            const gain2 = ctx.createGain();
            osc2.type = 'sine';
            osc2.frequency.setValueAtTime(1046.5, now + 0.11);
            gain2.gain.setValueAtTime(0.001, now + 0.11);
            gain2.gain.linearRampToValueAtTime(0.24, now + 0.13);
            gain2.gain.exponentialRampToValueAtTime(0.001, now + 0.34);
            osc2.connect(gain2);
            gain2.connect(ctx.destination);
            osc2.start(now + 0.11);
            osc2.stop(now + 0.36);
        } catch {}
    };

    if (ctx.state === 'suspended') {
        ctx.resume().then(trigger).catch(() => {});
    } else {
        trigger();
    }
    return true;
}
