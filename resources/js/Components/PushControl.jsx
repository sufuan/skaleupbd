import { t } from '@/lib/i18n';
import { disablePush, enablePush, pushState, registerPushWorker } from '@/lib/push';
import { useEffect, useState } from 'react';

// Browser Web Push permission, asked for only where it matters
// (owner order 2026-12-14): no always-visible header button. The
// prompt appears inside Call Center (incoming calls ring through
// it), a quiet row sits in the bell panel, and a manual on/off
// lives in Call Center > PBX Setup. Once permission is granted
// and this browser is subscribed, every prompt disappears.

const SNOOZE_KEY = 'push-prompt-snoozed-until';
const SNOOZE_MS = 3 * 24 * 60 * 60 * 1000;

const BellIcon = ({ size = 18 }) => (
    <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
        <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9" />
        <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0" />
    </svg>
);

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
            return apply(await enablePush());
        } catch (e) {
            setError(e?.message ? t(e.message) : t('Something went wrong. Please try again.'));
            return apply(await pushState().catch(() => state));
        } finally {
            setBusy(false);
        }
    };

    const disable = async () => {
        setBusy(true);
        try {
            return apply(await disablePush());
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

// Contextual prompt at the top of Call Center pages. Hidden when
// on, unsupported, still loading, or snoozed with "Later".
export function CallNotificationPrompt() {
    const { state, busy, error, enable } = usePush();
    const [snoozed, setSnoozed] = useState(() => {
        try { return Number(localStorage.getItem(SNOOZE_KEY) || 0) > Date.now(); } catch { return false; }
    });
    const [showHint, setShowHint] = useState(false);

    if (snoozed || state === null || state === 'on' || state === 'unsupported') return null;

    const later = () => {
        try { localStorage.setItem(SNOOZE_KEY, String(Date.now() + SNOOZE_MS)); } catch { /* private mode */ }
        setSnoozed(true);
    };
    const allow = async () => {
        const next = await enable();
        if (next === 'denied') setShowHint(true);
    };

    return (
        <div className="push-prompt" role="region" aria-label={t('Allow notifications')}>
            <span className="push-prompt-ic"><BellIcon /></span>
            <span className="push-prompt-text">
                <b>{t('Get call alerts on this device')}</b>
                <span>{t('Allow notifications so incoming calls ring here, even when this tab is minimized.')}</span>
                {(showHint || state === 'denied') && <BlockedHint />}
                {error && <span className="push-prompt-err">{error}</span>}
            </span>
            <span className="push-prompt-actions">
                <button type="button" className="push-allow-btn" onClick={allow} disabled={busy}>
                    {busy ? t('Working...') : t('Allow notifications')}
                </button>
                <button type="button" className="push-later-btn" onClick={later}>{t('Later')}</button>
            </span>
        </div>
    );
}

// Quiet row at the top of the bell panel - only while off/blocked.
export function NotificationPanelRow() {
    const { state, busy, error, enable } = usePush();
    const [showHint, setShowHint] = useState(false);

    if (state === null || state === 'on' || state === 'unsupported') return null;

    const allow = async () => {
        const next = await enable();
        if (next === 'denied') setShowHint(true);
    };

    return (
        <div className="push-panel-row">
            <span className="push-prompt-ic sm"><BellIcon size={15} /></span>
            <span className="push-prompt-text">
                <b>{t('Call alerts are off')}</b>
                <span>{t('Allow notifications so incoming calls ring on this device.')}</span>
                {(showHint || state === 'denied') && <BlockedHint />}
                {error && <span className="push-prompt-err">{error}</span>}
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
                {error && <span className="push-prompt-err">{error}</span>}
            </span>
            {state === 'on' ? (
                <span className="push-on-wrap">
                    <span className="push-on-dot" aria-hidden="true" />
                    <button type="button" className="push-later-btn" onClick={disable} disabled={busy}>{t('Turn off')}</button>
                </span>
            ) : state !== 'unsupported' && (
                <button type="button" className="push-allow-btn" onClick={allow} disabled={busy}>
                    {busy ? t('Working...') : t('Allow notifications')}
                </button>
            )}
        </div>
    );
}

export default CallNotificationPrompt;
