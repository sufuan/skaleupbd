import test, { after } from 'node:test';
import assert from 'node:assert/strict';

const storage = new Map();
globalThis.localStorage = {
    getItem: (k) => (storage.has(k) ? storage.get(k) : null),
    setItem: (k, v) => storage.set(k, String(v)),
};
const browserNotifs = [];
globalThis.Notification = class {
    static permission = 'granted';
    constructor(title, opts) {
        browserNotifs.push({ title, opts });
    }
};
globalThis.window = { addEventListener: () => {} };

let isHidden = false;
let hasFocusVal = true;
globalThis.document = {
    get hidden() { return isHidden; },
    get visibilityState() { return isHidden ? 'hidden' : 'visible'; },
    hasFocus: () => hasFocusVal,
};

const mod = await import('./notificationSound.js');

after(() => {
    mod.closeNotificationChannel();
});

test('active browser shows toast ONLY and never fires browser Notification or duplicate', () => {
    isHidden = false;
    hasFocusVal = true;
    let toastCount = 0;
    const beforeBrowser = browserNotifs.length;

    mod.notifyIncomingMessage({ id: 501, title: 'Customer A', body: 'Hi', onToast: () => { toastCount++; } });
    assert.equal(toastCount, 1);
    assert.equal(browserNotifs.length, beforeBrowser);

    // Duplicate call for same message ID must be ignored completely
    mod.notifyIncomingMessage({ id: 501, title: 'Customer A', body: 'Hi', onToast: () => { toastCount++; } });
    assert.equal(toastCount, 1);
    assert.equal(browserNotifs.length, beforeBrowser);
});

test('hidden or unfocused browser fires browser Notification ONLY and never shows toast', () => {
    isHidden = true;
    hasFocusVal = false;
    let toastCount = 0;
    const beforeBrowser = browserNotifs.length;

    mod.notifyIncomingMessage({ id: 502, title: 'Customer B', body: 'Price?', onToast: () => { toastCount++; } });
    assert.equal(toastCount, 0);
    assert.equal(browserNotifs.length, beforeBrowser + 1);
    assert.equal(browserNotifs[browserNotifs.length - 1].opts.tag, 'scalenow-msg-502');

    // Duplicate call ignored
    mod.notifyIncomingMessage({ id: 502, title: 'Customer B', body: 'Price?', onToast: () => { toastCount++; } });
    assert.equal(browserNotifs.length, beforeBrowser + 1);

    // Visible but unfocused window (user working in another app) -> browser Notification ONLY
    isHidden = false;
    hasFocusVal = false;
    mod.notifyIncomingMessage({ id: 503, title: 'Customer C', body: 'Order', onToast: () => { toastCount++; } });
    assert.equal(toastCount, 0);
    assert.equal(browserNotifs.length, beforeBrowser + 2);
});
