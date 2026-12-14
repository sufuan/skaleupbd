// Browser Web Push helpers for the signed-in app: register the
// service worker, read the current state, subscribe / unsubscribe
// this browser against the /push endpoints. Used by the topbar
// control in AppLayout.

function csrfHeaders() {
    const xsrf = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': xsrf ? decodeURIComponent(xsrf[1]) : '',
    };
}

export function pushSupported() {
    return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
}

export async function registerPushWorker() {
    if (!pushSupported()) return null;
    try {
        return await navigator.serviceWorker.register('/sw.js');
    } catch {
        return null;
    }
}

// 'unsupported' | 'off' (can ask) | 'on' (subscribed) | 'denied'
// The permission is a synchronous read and is answered FIRST, so a
// browser that has notifications blocked shows Blocked on the very
// first paint after a reload, with no click needed (Round 2
// follow-up 25b). The subscription check reads the page's existing
// registration via getRegistration(): serviceWorker.ready stays
// pending forever when no registration is active yet, which used to
// leave the control stuck on its placeholder instead of a state.
export async function pushState() {
    if (!pushSupported()) return 'unsupported';
    if (Notification.permission === 'denied') return 'denied';
    if (Notification.permission !== 'granted') return 'off';
    try {
        const reg = await navigator.serviceWorker.getRegistration();
        if (!reg) return 'off';
        const sub = await reg.pushManager.getSubscription();
        return sub ? 'on' : 'off';
    } catch {
        return 'off';
    }
}

function urlBase64ToUint8Array(base64String) {
    const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
    const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
    const raw = window.atob(base64);
    const out = new Uint8Array(raw.length);
    for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
}

// Turns push on for this browser. Returns 'on' | 'denied' | 'off'
// (prompt dismissed). Every failure THROWS with a seller-readable
// message: the old version swallowed errors and returned 'off', so a
// blocked key fetch or a failed subscribe looked exactly like
// nothing happening at all (Round 2, item 25).
// serviceWorker.ready never resolves when registration failed, so
// awaiting it bare left the Allow button spinning forever with no
// message (the second-phone "button does nothing" report).
function withTimeout(promise, ms) {
    return Promise.race([
        promise,
        new Promise((_, reject) => setTimeout(() => reject(new Error('timeout')), ms)),
    ]);
}

async function requestPermission() {
    try {
        return await Notification.requestPermission();
    } catch {
        // Older Safari only supports the callback form.
        return new Promise((resolve) => Notification.requestPermission(resolve));
    }
}

export async function enablePush() {
    if (!pushSupported()) {
        throw new Error('This browser cannot show notifications. Try Chrome on a phone or computer.');
    }
    // Ask FIRST, inside the tap: fetching the key before asking
    // spends the user gesture, and some browsers then refuse to
    // show the permission prompt at all. When permission is
    // already blocked the browser shows NO popup and answers
    // 'denied' at once - the caller must say so, never stay silent.
    const permission = await requestPermission();
    if (permission === 'denied') return 'denied';
    if (permission !== 'granted') return 'off'; // dismissed / not given
    let reg = await registerPushWorker();
    if (!reg) {
        try {
            reg = await withTimeout(navigator.serviceWorker.ready, 8000);
        } catch {
            throw new Error('Could not start notifications on this browser. Reload the page and try again.');
        }
    }
    let key;
    try {
        const keyRes = await fetch('/push/public-key', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        if (!keyRes.ok) throw new Error('bad response');
        ({ key } = await keyRes.json());
    } catch {
        throw new Error('Could not reach the notification service. Please try again.');
    }
    if (!key) throw new Error('Notifications are not set up on the server yet.');
    const subscribe = () => reg.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: urlBase64ToUint8Array(key),
    });
    let sub;
    try {
        sub = await reg.pushManager.getSubscription();
        if (!sub) sub = await subscribe();
    } catch (e) {
        // A stale subscription made with an old server key makes
        // subscribe() throw InvalidStateError forever; drop it and
        // subscribe fresh once before giving up.
        try {
            const stale = await reg.pushManager.getSubscription();
            if (stale) await stale.unsubscribe();
            sub = await subscribe();
        } catch {
            throw new Error('Could not turn on notifications on this device. Please try again.');
        }
    }
    let res;
    try {
        res = await fetch('/push/subscribe', {
            method: 'POST',
            headers: csrfHeaders(),
            credentials: 'same-origin',
            body: JSON.stringify(sub.toJSON()),
        });
    } catch {
        throw new Error('Could not save your notification setting. Please try again.');
    }
    if (!res.ok) throw new Error('Could not save your notification setting. Please try again.');
    return 'on';
}

export async function disablePush() {
    if (!pushSupported()) return 'unsupported';
    let reg;
    try {
        reg = await withTimeout(navigator.serviceWorker.ready, 8000);
    } catch {
        throw new Error('Could not turn off notifications. Reload the page and try again.');
    }
    const sub = await reg.pushManager.getSubscription().catch(() => null);
    if (!sub) return 'off';
    try {
        await fetch('/push/unsubscribe', {
            method: 'POST',
            headers: csrfHeaders(),
            credentials: 'same-origin',
            body: JSON.stringify({ endpoint: sub.endpoint }),
        });
        await sub.unsubscribe();
    } catch {
        throw new Error('Could not turn off notifications. Please try again.');
    }
    return 'off';
}
