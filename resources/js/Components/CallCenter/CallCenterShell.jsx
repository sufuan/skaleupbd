import '../../../css/callcenter-seller.css';
import { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { Head, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { answerIncoming, dialWithApp, ensurePhone, getPhoneState, hangupPhone, setPhoneAudio, subscribePhone, toggleMutePhone } from '@/lib/phone';
import { AlertBox, Icon, Modal } from './Primitives';
import { d, fmtTimer, isValidBdPhone, normalizeBdPhone } from './helpers';

const CallCenterCtx = createContext(null);

export function useCallCenter() {
    return useContext(CallCenterCtx);
}

const NOTIF_DISMISS_KEY = 'cc2_notif_later_until';

export default function CallCenterShell({ title, shell = {}, onPayRenewal, children }) {
    const [toasts, setToasts] = useState([]);
    const [padOpen, setPadOpen] = useState(false);
    const [padNum, setPadNum] = useState('');
    const [activeCall, setActiveCall] = useState(null);
    const [callBusy, setCallBusy] = useState(false);
    const [orderPrompt, setOrderPrompt] = useState(null);
    const [sipState, setSipState] = useState(() => getPhoneState());

    const ringTimerRef = useRef(null);
    const secTimerRef = useRef(null);
    const notifiedIncomingIdRef = useRef(null);

    const notify = useCallback((text, isError = false) => {
        const id = Date.now() + Math.random();
        setToasts((prev) => [...prev, { id, text, isError }]);
        setTimeout(() => {
            setToasts((prev) => prev.filter((x) => x.id !== id));
        }, 3600);
    }, []);

    // Owner Notification Banner state (Section 11.জ — browser Notification API).
    const [showNotifBanner, setShowNotifBanner] = useState(() => {
        if (!shell.is_owner || typeof window === 'undefined' || !('Notification' in window)) return false;
        if (window.Notification.permission === 'granted') return false;
        try {
            return Number(localStorage.getItem(NOTIF_DISMISS_KEY) || 0) < Date.now();
        } catch {
            return true;
        }
    });

    const allowBrowserNotifications = async () => {
        if (typeof window === 'undefined' || !('Notification' in window)) {
            setShowNotifBanner(false);
            return;
        }
        try {
            const perm = await window.Notification.requestPermission();
            if (perm === 'granted') {
                notify(t('Notifications enabled'));
                setShowNotifBanner(false);
            } else if (perm === 'denied') {
                notify(t('Notifications are blocked in your browser settings.'), true);
                setShowNotifBanner(false);
            }
        } catch {
            setShowNotifBanner(false);
        }
    };

    const dismissNotifLater = () => {
        try {
            localStorage.setItem(NOTIF_DISMISS_KEY, String(Date.now() + 24 * 60 * 60 * 1000));
        } catch { /* private browsing */ }
        setShowNotifBanner(false);
    };

    // Subscribe to real production SIP transport when telephony_mode === 'sip'.
    useEffect(() => {
        if (shell.telephony_mode !== 'sip') return undefined;
        ensurePhone();
        return subscribePhone(setSipState);
    }, [shell.telephony_mode]);

    // Trigger browser Notification on incoming SIP call when permitted.
    useEffect(() => {
        const inc = sipState?.pendingIncoming;
        if (!inc || !inc.id || notifiedIncomingIdRef.current === inc.id) return;
        notifiedIncomingIdRef.current = inc.id;
        if (typeof window !== 'undefined' && 'Notification' in window && window.Notification.permission === 'granted') {
            try {
                new window.Notification(t('Incoming call'), {
                    body: `${inc.name || t('Unknown caller')} · ${inc.phone || ''}`,
                });
            } catch { /* ignore */ }
        }
    }, [sipState?.pendingIncoming]);

    useEffect(() => () => {
        clearTimeout(ringTimerRef.current);
        clearInterval(secTimerRef.current);
    }, []);

    const startCall = useCallback(async ({ phone, name, orderId = null, invoice = '', missedCallbackId = null }) => {
        if (!shell.setup_done) {
            notify(t('Finish call setup first'), true);
            return;
        }
        if (shell.block_reason) {
            notify(shell.block_reason, true);
            return;
        }
        if (activeCall || callBusy) {
            notify(t('A call is in progress'), true);
            return;
        }

        const cleanPhone = normalizeBdPhone(phone);
        if (!isValidBdPhone(cleanPhone)) {
            notify(t('Enter a valid number'), true);
            return;
        }

        setCallBusy(true);
        try {
            if (shell.telephony_mode === 'sip') {
                const start = await dialWithApp({ phone: cleanPhone, orderId, name: name || '' });
                setActiveCall({
                    mode: 'sip',
                    callId: start?.call_log_id || null,
                    name: name || t('Unknown'),
                    phone: cleanPhone,
                    orderId,
                    invoice,
                    missedCallbackId,
                    state: 'ringing',
                    sec: 0,
                    mute: false,
                });
                router.reload({ preserveScroll: true });
                return;
            }

            const { data } = await axios.post('/call-center/session/start', {
                phone: cleanPhone,
                order_id: orderId,
                missed_callback_id: missedCallbackId,
                customer_name: name || '',
            });

            const callObj = {
                mode: 'mock',
                callId: data.call_id,
                name: name || t('Unknown'),
                phone: cleanPhone,
                orderId,
                invoice,
                missedCallbackId,
                state: 'ringing',
                sec: 0,
                mute: false,
            };
            setActiveCall(callObj);
            router.reload({ preserveScroll: true });

            // MockTelephonyProvider: 2.4s ring -> connected talking + live timer.
            ringTimerRef.current = setTimeout(async () => {
                try {
                    await axios.post(`/call-center/session/${data.call_id}/answered`);
                } catch { /* ignore if already hung up */ }
                setActiveCall((cur) => {
                    if (!cur || cur.callId !== data.call_id || cur.state !== 'ringing') return cur;
                    clearInterval(secTimerRef.current);
                    secTimerRef.current = setInterval(() => {
                        setActiveCall((c) => (c && c.state === 'talking' ? { ...c, sec: c.sec + 1 } : c));
                    }, 1000);
                    return { ...cur, state: 'talking' };
                });
            }, 2400);
        } catch (err) {
            const msg = err?.response?.data?.message || err?.message || t('Network error. Please try again.');
            notify(msg, true);
        } finally {
            setCallBusy(false);
        }
    }, [activeCall, callBusy, notify, shell.block_reason, shell.setup_done, shell.telephony_mode]);

    const finishMockOrSipCall = async (noAnswer = false) => {
        if (!activeCall) return;
        clearTimeout(ringTimerRef.current);
        clearInterval(secTimerRef.current);
        const snap = activeCall;
        setActiveCall(null);

        if (snap.mode === 'sip') {
            hangupPhone();
            router.reload({ preserveScroll: true });
            return;
        }

        try {
            const { data } = await axios.post(`/call-center/session/${snap.callId}/hangup`, {
                no_answer: noAnswer,
                elapsed_sec: snap.sec,
            });
            router.reload({ preserveScroll: true });

            if (!data.answered) {
                notify(t('Customer did not answer'));
                return;
            }

            if (snap.orderId && data.evidence_id) {
                setOrderPrompt({
                    orderId: snap.orderId,
                    evidenceId: data.evidence_id,
                    name: snap.name,
                    invoice: snap.invoice,
                });
            } else if (data.minutes_charged > 0) {
                notify(`${d(data.minutes_charged)} ${t('min used')}`);
            }
        } catch (err) {
            notify(err?.response?.data?.message || t('Network error. Please try again.'), true);
        }
    };

    const submitOrderPrompt = (confirmed) => {
        if (!orderPrompt) return;
        const p = orderPrompt;
        setOrderPrompt(null);
        router.post(
            `/call-center/orders/${p.orderId}/result`,
            { evidence_id: p.evidenceId, confirmed },
            { preserveScroll: true }
        );
    };

    const dialFromPad = () => {
        const clean = normalizeBdPhone(padNum);
        if (!isValidBdPhone(clean)) {
            notify(t('Enter a valid number (01XXXXXXXXX)'), true);
            return;
        }
        setPadOpen(false);
        setPadNum('');
        startCall({ phone: clean, name: t('Unknown') });
    };

    const handlePayOverdue = () => {
        if (onPayRenewal) {
            onPayRenewal();
        } else {
            router.visit('/call-center/setup?pay=renew');
        }
    };

    // Sync SIP incoming / active bar when production SIP mode is active.
    const sipIncoming = shell.telephony_mode === 'sip' && !activeCall ? sipState?.pendingIncoming : null;

    return (
        <CallCenterCtx.Provider value={{ startCall, notify, shell }}>
            <AppLayout>
                <Head title={title} />
                <div className="cc2">
                    {showNotifBanner ? (
                        <AlertBox
                            tone="mu"
                            icon="bell"
                            action={(
                                <span className="cc2-row" style={{ gap: 6 }}>
                                    <button type="button" className="cc2-btn sm2" onClick={allowBrowserNotifications}>
                                        {t('Allow')}
                                    </button>
                                    <button type="button" className="cc2-btn sm2 ghost" onClick={dismissNotifLater}>
                                        {t('Later')}
                                    </button>
                                </span>
                            )}
                        >
                            <b>{t('Turn on call alerts')}</b>
                            <div className="cc2-sm cc2-mut">
                                {t('Know about incoming calls even if the tab is minimized.')}
                            </div>
                        </AlertBox>
                    ) : null}

                    {shell.setup_done && shell.fee_overdue && !onPayRenewal ? (
                        <AlertBox
                            tone="er"
                            icon="alert"
                            action={shell.is_owner ? (
                                <button type="button" className="cc2-btn sm2 des" onClick={handlePayOverdue}>
                                    {t('Pay now')}
                                </button>
                            ) : null}
                        >
                            <b>{t('Monthly fee is overdue')}</b>
                            <div className="cc2-sm">
                                {t('Calls stay off until you pay. Reports remain available.')}
                            </div>
                        </AlertBox>
                    ) : null}

                    {children}
                </div>

                {/* Floating DialPad, Active CallBar, Toasts & Order Outcome Dialog */}
                <div className="cc2-portal">
                    {shell.telephony_mode === 'sip' ? (
                        <audio ref={(el) => setPhoneAudio(el)} autoPlay playsInline style={{ display: 'none' }} />
                    ) : null}
                    {toasts.length > 0 ? (
                        <div className="cc2-toast-stack" aria-live="polite">
                            {toasts.map((ts) => (
                                <div key={ts.id} className={`cc2-ts ${ts.isError ? 'err' : ''}`}>
                                    <Icon name={ts.isError ? 'alert' : 'check'} size={18} />
                                    <span>{ts.text}</span>
                                </div>
                            ))}
                        </div>
                    ) : null}

                    {padOpen ? (
                        <div className="cc2-pad" role="dialog" aria-label={t('Dial pad')}>
                            <b>{t('Dial pad')}</b>
                            <input
                                className="cc2-inp"
                                type="tel"
                                style={{ marginTop: 8 }}
                                value={padNum}
                                onChange={(e) => setPadNum(e.target.value)}
                                placeholder="01XXXXXXXXX"
                                aria-label={t('Phone')}
                            />
                            <div className="cc2-keys">
                                {['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'].map((k) => (
                                    <button key={k} type="button" onClick={() => setPadNum((v) => v + k)}>
                                        {k}
                                    </button>
                                ))}
                            </div>
                            <div className="cc2-row">
                                <button
                                    type="button"
                                    className="cc2-btn out"
                                    aria-label={t('Backspace')}
                                    onClick={() => setPadNum((v) => v.slice(0, -1))}
                                >
                                    ⌫
                                </button>
                                <button type="button" className="cc2-btn" style={{ flex: 1 }} onClick={dialFromPad}>
                                    {t('Call')}
                                </button>
                            </div>
                        </div>
                    ) : null}

                    <button
                        type="button"
                        className="cc2-fab"
                        title={t('Dial pad')}
                        aria-label={t('Dial pad')}
                        aria-expanded={padOpen}
                        onClick={() => setPadOpen((v) => !v)}
                    >
                        <Icon name="phone" size={22} />
                    </button>

                    {sipIncoming ? (
                        <div className="cc2-callbar" role="region" aria-label={t('Incoming call')}>
                            <span className="cc2-pulse" />
                            <div style={{ flex: 1, minWidth: 140 }}>
                                <b>{sipIncoming.name || t('Unknown caller')}</b>
                                <div className="cc2-xs" style={{ opacity: 0.75 }}>
                                    {sipIncoming.phone} · {t('Incoming call')} · {shell.actor_name}
                                </div>
                            </div>
                            <b style={{ fontSize: 17 }}>00:00</b>
                            <button type="button" className="cc2-btn ok" onClick={() => answerIncoming()}>
                                {t('Answer')}
                            </button>
                            <button type="button" className="cc2-btn des" onClick={() => hangupPhone()}>
                                {t('Decline')}
                            </button>
                        </div>
                    ) : null}

                    {activeCall ? (
                        <div className="cc2-callbar" role="region" aria-label={t('Active call')}>
                            <span className="cc2-pulse" />
                            <div style={{ flex: 1, minWidth: 140 }}>
                                <b>{activeCall.name}</b>
                                <div className="cc2-xs" style={{ opacity: 0.75 }}>
                                    {activeCall.phone} · {activeCall.state === 'ringing' ? t('Ringing...') : t('Talking')} · {shell.actor_name}
                                </div>
                            </div>
                            <b style={{ fontSize: 17 }}>{fmtTimer(activeCall.sec)}</b>
                            {activeCall.state === 'ringing' ? (
                                <>
                                    {activeCall.mode === 'mock' ? (
                                        <button
                                            type="button"
                                            className="cc2-btn dark-out"
                                            onClick={() => finishMockOrSipCall(true)}
                                        >
                                            {t('Demo: no answer')}
                                        </button>
                                    ) : null}
                                    <button type="button" className="cc2-btn des" onClick={() => finishMockOrSipCall(false)}>
                                        {t('Hang up')}
                                    </button>
                                </>
                            ) : (
                                <>
                                    <button
                                        type="button"
                                        className="cc2-btn dark-out"
                                        onClick={() => {
                                            if (activeCall.mode === 'sip') toggleMutePhone();
                                            setActiveCall((c) => (c ? { ...c, mute: !c.mute } : c));
                                        }}
                                    >
                                        {activeCall.mute ? t('Unmute') : t('Mute')}
                                    </button>
                                    <button type="button" className="cc2-btn des" onClick={() => finishMockOrSipCall(false)}>
                                        {t('End call')}
                                    </button>
                                </>
                            )}
                        </div>
                    ) : null}

                    {orderPrompt ? (
                        <Modal
                            title={t('What happened to the order?')}
                            description={`${orderPrompt.name}${orderPrompt.invoice ? ` · ${orderPrompt.invoice}` : ''}`}
                        >
                            <div className="cc2-mact" style={{ justifyContent: 'stretch', flexDirection: 'column' }}>
                                <button type="button" className="cc2-btn lg" onClick={() => submitOrderPrompt(true)}>
                                    {t('Order confirmed')}
                                </button>
                                <button type="button" className="cc2-btn out lg" onClick={() => submitOrderPrompt(false)}>
                                    {t('Call again later')}
                                </button>
                            </div>
                        </Modal>
                    ) : null}
                </div>
            </AppLayout>
        </CallCenterCtx.Provider>
    );
}
