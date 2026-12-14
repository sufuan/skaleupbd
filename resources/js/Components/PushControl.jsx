import { t } from '@/lib/i18n';
import { disablePush, enablePush, pushState, registerPushWorker } from '@/lib/push';
import { useEffect, useState } from 'react';

// Browser Web Push permission, asked for only where it matters
// (owner order 2026-12-14): no always-visible header button. The
// prompt appears inside Call Center (incoming calls ring through
// it), a quiet row sits in the bell panel, and a manual on/off
// lives in Call Center > PBX Setup. The state is always spelled
// out (owner order 2026-12-14, second phone): green
// "Notifications on" + Turn off when granted and subscribed,
// "Notifications off" + Allow notifications otherwise, and every
// tap answers back - blocked, dismissed and failed subscribes
// show a message, never silence.

const SNOOZE_KEY = 'push-prompt-snoozed-until';
const SNOOZE_MS = 3 * 24 * 60 * 60 * 1000;

const BellIcon = ({ size = 18 }) => (
    <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
        <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9" />
        <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0" />
    </svg>
);

// One toast for the whole page, however many prompt instances are
// mounted: the first PushToast wins, the rest render nothing.
let toastMounted = false;
function pushToast(kind, message) {
    window.dispatchEvent(new CustomEvent('skaleup:push-toast', { detail: { kind, message } }));
}
function PushToast() {
    const [toast, setToast] = useState(null);
    const [owner] = useState(() => {
        if (toastMounted) return false;
        toastMounted = true;
        return true;
    });
    useEffect(() => {
        if (!owner) return undefined;
        let timer;
        const onToast = (e) => {
            setToast(e.detail);
            clearTimeout(timer);
            timer = setTimeout(() => setToast(null), 6000);
        };
        window.addEventListener('skaleup:push-toast', onToast);
        return () => {
            clearTimeout(timer);
            window.removeEventListener('skaleup:push-toast', onToast);
            toastMounted = false;
        };
    }, [owner]);
    if (!owner || !toast) return null;
    return (
        <div className={`push-toast ${toast.kind}`} role="alert">
            <span>{toast.message}</span>
            <button type="button" aria-label={t('Close')} onClick={() => setToast(null)}>×</button>
        </div>
    );
}

// Clear on/off pill so the state reads at a glance on any phone.
function StateBadge({ state }) {
    if (state === 'on') {
        return <span className="push-state-badge on"><span className="push-on-dot" aria-hidden="true" />{t('Notifications on')}</span>;
    }
    if (state === 'denied') {
        return <span className="push-state-badge blocked"><span className="push-off-dot" aria-hidden="true" />{t('Notifications blocked')}</span>;
    }
    return <span className="push-state-badge off"><span className="push-off-dot" aria-hidden="true" />{t('Notifications off')}</span>;
}

// Shared state for every prompt instance on the page: enabling in
// one place hides the others at once, and returning to the tab
// re-reads the browser's true permission (the seller may have
// allowed it in site settings meanwhile).
function usePush() {
    const [state, setState] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);

    useEffect(() => {
        registerPushWorker();
        let live = true;
        const refresh = () => { pushState().then((s) => { if (live) setState(s); }).catch(() => {}); };
        const onSync = (e) => { if (live && e.detail) setState(e.detail); };
        const onVisible = () => { if (document.visibilityState === 'visible') refresh(); };
        refresh();
        window.addEventListener('skaleup:push-state', onSync);
        document.addEventListener('visibilitychange', onVisible);
        window.addEventListener('focus', refresh);
        return () => {
            live = false;
            window.removeEventListener('skaleup:push-state', onSync);
            document.removeEventListener('visibilitychange', onVisible);
            window.removeEventListener('focus', refresh);
        };
    }, []);

    const apply = (next) => {
        setState(next);
        window.dispatchEvent(new CustomEvent('skaleup:push-state', { detail: next }));
        return next;
    };

    // One tap: enablePush asks the browser directly
    // (Notification.requestPermission) and subscribes this browser.
    const enable = async () => {
        setBusy(true);
        setError(null);
        try {
            const next = apply(await enablePush());
            // Every outcome speaks: on the second phone the browser
            // showed no popup at all (already blocked, or the
            // prompt was dismissed) and the tap looked dead.
            if (next === 'on') {
                pushToast('ok', t('Notifications on - incoming calls will ring on this device.'));
            } else if (next === 'denied') {
                pushToast('err', t('Notifications are blocked in this browser. Follow the steps shown to allow them.'));
            } else {
                const msg = t('Permission was not given. Tap Allow notifications and choose Allow in the browser popup.');
                setError(msg);
                pushToast('err', msg);
            }
            return next;
        } catch (e) {
            const msg = e?.message ? t(e.message) : t('Something went wrong. Please try again.');
            setError(msg);
            pushToast('err', msg);
            return apply(await pushState().catch(() => state));
        } finally {
            setBusy(false);
        }
    };

    const disable = async () => {
        setBusy(true);
        setError(null);
        try {
            const next = apply(await disablePush());
            pushToast('ok', t('Notifications off on this device.'));
            return next;
        } catch (e) {
            const msg = e?.message ? t(e.message) : t('Something went wrong. Please try again.');
            setError(msg);
            pushToast('err', msg);
            return apply(await pushState().catch(() => state));
        } finally {
            setBusy(false);
        }
    };

    return { state, busy, error, enable, disable };
}

// Shown when the browser has notifications blocked: no website
// can reopen that prompt, so say the one path plainly.
function BlockedHint() {
    return (
        <p className="push-blocked-hint">
            {t('Notifications are blocked for this site in your browser. Tap the lock icon in the address bar, open Site settings, set Notifications to Allow, then come back here.')}
        </p>
    );
}

// Contextual prompt at the top of Call Center pages. Shows the
// state either way: green "Notifications on" + Turn off, or
// "Notifications off" + Allow notifications. Hidden only while
// loading, on an unsupported browser, or snoozed with "Later"
// (snooze applies to the off state only).
export function CallNotificationPrompt() {
    const { state, busy, error, enable, disable } = usePush();
    const [snoozed, setSnoozed] = useState(() => {
        try { return Number(localStorage.getItem(SNOOZE_KEY) || 0) > Date.now(); } catch { return false; }
    });
    const [showHint, setShowHint] = useState(false);

    if (state === null || state === 'unsupported' || (snoozed && state !== 'on')) return <PushToast />;

    const later = () => {
        try { localStorage.setItem(SNOOZE_KEY, String(Date.now() + SNOOZE_MS)); } catch { /* private mode */ }
        setSnoozed(true);
    };
    const allow = async () => {
        const next = await enable();
        if (next === 'denied') setShowHint(true);
    };

    const on = state === 'on';
    return (
        <>
            <div className={`push-prompt${on ? ' is-on' : ''}`} role="region" aria-label={t('Call notifications')}>
                <span className="push-prompt-ic"><BellIcon /></span>
                <span className="push-prompt-text">
                    <b>{on ? t('Notifications on') : t('Get call alerts on this device')}</b>
                    <span>{on
                        ? t('On for this browser - incoming calls ring here.')
                        : t('Allow notifications so incoming calls ring here, even when this tab is minimized.')}</span>
                    {(showHint || state === 'denied') && <BlockedHint />}
                    {error && <span className="push-prompt-err" role="alert">{error}</span>}
                </span>
                <span className="push-prompt-actions">
                    <StateBadge state={state} />
                    {on ? (
                        <button type="button" className="push-later-btn" onClick={disable} disabled={busy}>
                            {busy ? t('Working...') : t('Turn off')}
                        </button>
                    ) : (
                        <>
                            <button type="button" className="push-allow-btn" onClick={allow} disabled={busy}>
                                {busy ? t('Working...') : t('Allow notifications')}
                            </button>
                            <button type="button" className="push-later-btn" onClick={later}>{t('Later')}</button>
                        </>
                    )}
                </span>
            </div>
            <PushToast />
        </>
    );
}

// Quiet row at the top of the bell panel - only while off/blocked.
export function NotificationPanelRow() {
    const { state, busy, error, enable } = usePush();
    const [showHint, setShowHint] = useState(false);

    if (state === null || state === 'on' || state === 'unsupported') return <PushToast />;

    const allow = async () => {
        const next = await enable();
        if (next === 'denied') setShowHint(true);
    };

    return (
        <div className="push-panel-row">
            <span className="push-prompt-ic sm"><BellIcon size={15} /></span>
            <span className="push-prompt-text">
                <b>{t('Call alerts are off')}</b>
                <StateBadge state={state} />
                <span>{t('Allow notifications so incoming calls ring on this device.')}</span>
                {(showHint || state === 'denied') && <BlockedHint />}
                {error && <span className="push-prompt-err" role="alert">{error}</span>}
            </span>
            <button type="button" className="push-allow-btn sm" onClick={allow} disabled={busy}>
                {busy ? t('Working...') : t('Allow')}
            </button>
        </div>
    );
}

// Manual on/off inside Call Center > PBX Setup - the permanent
// home for the setting, whatever the prompts do.
export function NotificationSettingsRow() {
    const { state, busy, error, enable, disable } = usePush();
    const [showHint, setShowHint] = useState(false);

    if (state === null) return null;

    const allow = async () => {
        const next = await enable();
        if (next === 'denied') setShowHint(true);
    };

    return (
        <div className="push-settings-row">
            <span className="push-prompt-ic"><BellIcon /></span>
            <span className="push-prompt-text">
                <b>{t('Call notifications')}</b>
                <span>
                    {state === 'on'
                        ? t('On for this browser - incoming calls ring here.')
                        : state === 'unsupported'
                            ? t('This browser cannot show notifications. Try Chrome on a phone or computer.')
                            : t('Allow notifications so incoming calls ring here, even when this tab is minimized.')}
                </span>
                {(showHint || state === 'denied') && <BlockedHint />}
                {error && <span className="push-prompt-err" role="alert">{error}</span>}
            </span>
            <span className="push-prompt-actions">
                {state !== 'unsupported' && <StateBadge state={state} />}
                {state === 'on' ? (
                    <button type="button" className="push-later-btn" onClick={disable} disabled={busy}>
                        {busy ? t('Working...') : t('Turn off')}
                    </button>
                ) : state !== 'unsupported' && (
                    <button type="button" className="push-allow-btn" onClick={allow} disabled={busy}>
                        {busy ? t('Working...') : t('Allow notifications')}
                    </button>
                )}
            </span>
        </div>
    );
}

export default CallNotificationPrompt;
