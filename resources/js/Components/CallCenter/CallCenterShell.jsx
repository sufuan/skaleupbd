import '../../../css/callcenter-seller.css';
import { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { Head, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import {
    answerIncoming,
    clearPhoneCall,
    dialWithApp,
    ensurePhone,
    getPhoneState,
    hangupPhone,
    sendDtmfPhone,
    setPhoneAudio,
    subscribePhone,
    toggleMutePhone,
} from '@/lib/phone';
import { AlertBox, Icon } from './Primitives';
import { d, isValidBdPhone, normalizeBdPhone } from './helpers';
import { V5CallBar, V5DialPad, V5Fab, V5OrderModal } from './V5Phone';
import { fmtClock } from '@/Components/CallPanel';

const CallCenterCtx = createContext(null);

export function useCallCenter() {
    return useContext(CallCenterCtx);
}

const NOTIF_DISMISS_KEY = 'cc2_notif_later_until';

export default function CallCenterShell({ title, shell = {}, onPayRenewal, children }) {
    const [toasts, setToasts] = useState([]);
    const [padOpen, setPadOpen] = useState(false);
    const [padNum, setPadNum] = useState('');
    const [dialErr, setDialErr] = useState('');
    const [callBusy, setCallBusy] = useState(false);
    const [minimized, setMinimized] = useState(false);
    const [keysOpen, setKeysOpen] = useState(false);
    const [modalOpen, setModalOpen] = useState(false);
    const [resolved, setResolved] = useState(false);
    const [customer, setCustomer] = useState(null);
    const [recent, setRecent] = useState([]);

    const [sipState, setSipState] = useState(() => getPhoneState());
    const [mockCall, setMockCall] = useState(null);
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

    // Subscribe to real WebRTC/SIP telephony store
    useEffect(() => {
        if (shell.telephony_mode !== 'sip') return undefined;
        ensurePhone();
        return subscribePhone(setSipState);
    }, [shell.telephony_mode]);

    // Trigger browser Notification on incoming call when permitted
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

    // Timer tick for SIP live call duration (counts ONLY after answer)
    const liveTalking = shell.telephony_mode === 'sip' && sipState.phase === 'in_call' && !!sipState.answeredAt;
    const [, setTick] = useState(0);
    useEffect(() => {
        if (!liveTalking) return undefined;
        const id = setInterval(() => setTick((x) => x + 1), 500);
        return () => clearInterval(id);
    }, [liveTalking]);

    // Recent calls sync from backend
    useEffect(() => {
        if (!padOpen) return;
        fetch('/call-center/recent', { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : { rows: [] }))
            .then((b) => setRecent(b.rows || []))
            .catch(() => {});
    }, [padOpen]);

    // Load customer + order lookup for active/incoming calls
    const activePhone = mockCall?.phone || sipState.phone || sipState.pendingIncoming?.phone || '';
    const activeOrderId = mockCall?.orderId || sipState.pendingIncoming?.order_id || null;
    useEffect(() => {
        if (!activePhone) return;
        const q = new URLSearchParams({ phone: activePhone });
        if (activeOrderId) q.set('order_id', activeOrderId);
        fetch(`/call-center/incoming?${q}`, { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : null))
            .then((data) => { if (data) setCustomer(data); })
            .catch(() => {});
    }, [activePhone, activeOrderId, sipState.phase]);

    // Auto-open Order Modal on answer/connect per v5 law
    useEffect(() => {
        if (liveTalking || mockCall?.state === 'talking') {
            setModalOpen(true);
        }
    }, [liveTalking, mockCall?.state]);

    const startCall = useCallback(async ({ phone, name, orderId = null, invoice = '', missedCallbackId = null }) => {
        const cleanPhone = normalizeBdPhone(phone);
        if (!isValidBdPhone(cleanPhone)) {
            notify(t('Enter a valid number'), true);
            return;
        }
        if (!shell.setup_done) {
            notify(t('Finish call setup first'), true);
            return;
        }
        if (shell.block_reason) {
            notify(shell.block_reason, true);
            return;
        }
        if (mockCall || callBusy) {
            notify(t('A call is in progress'), true);
            return;
        }

        setCallBusy(true);
        try {
            if (shell.telephony_mode === 'sip') {
                const r = await dialWithApp({ phone: cleanPhone, orderId, name: name || '' });
                if (!r.ok) {
                    notify(r.message || t('Unable to start call'), true);
                    return;
                }
                setMinimized(false);
                setResolved(false);
                router.reload({ preserveScroll: true });
                return;
            }

            const { data } = await axios.post('/call-center/session/start', {
                phone: cleanPhone,
                order_id: orderId,
                missed_callback_id: missedCallbackId,
                customer_name: name || '',
            });

            setMockCall({
                callId: data.call_id,
                name: name || t('Unknown'),
                phone: cleanPhone,
                orderId,
                invoice,
                missedCallbackId,
                state: 'ringing',
                answeredAt: null,
                sec: 0,
                mute: false,
            });
            setMinimized(false);
            setResolved(false);
            router.reload({ preserveScroll: true });

            ringTimerRef.current = setTimeout(async () => {
                try { await axios.post(`/call-center/session/${data.call_id}/answered`); } catch { /* ignore */ }
                setMockCall((cur) => {
                    if (!cur || cur.callId !== data.call_id || cur.state !== 'ringing') return cur;
                    clearInterval(secTimerRef.current);
                    secTimerRef.current = setInterval(() => {
                        setMockCall((c) => (c && c.state === 'talking' ? { ...c, sec: c.sec + 1 } : c));
                    }, 1000);
                    return { ...cur, state: 'talking', answeredAt: Date.now() };
                });
            }, 2400);
        } catch (err) {
            const msg = err?.response?.data?.message || err?.message || t('Network error. Please try again.');
            notify(msg, true);
        } finally {
            setCallBusy(false);
        }
    }, [shell.setup_done, shell.block_reason, shell.telephony_mode, mockCall, callBusy, notify]);

    const finishMockCall = async (noAnswer = false) => {
        if (!mockCall) return;
        clearTimeout(ringTimerRef.current);
        clearInterval(secTimerRef.current);
        const snap = mockCall;
        setMockCall(null);

        try {
            const { data } = await axios.post(`/call-center/session/${snap.callId}/hangup`, {
                no_answer: noAnswer,
                elapsed_sec: snap.sec,
            });
            router.reload({ preserveScroll: true });
            if (!data.answered) {
                notify(t('Customer did not answer'));
            } else if (data.minutes_charged > 0) {
                notify(`${d(data.minutes_charged)} ${t('min used')}`);
            }
        } catch (err) {
            notify(err?.response?.data?.message || t('Network error. Please try again.'), true);
        }
    };

    const dialFromPad = (targetPhone) => {
        const clean = normalizeBdPhone(targetPhone || padNum);
        if (!isValidBdPhone(clean)) {
            setDialErr(t('Enter a valid number (01XXXXXXXXX)'));
            notify(t('Enter a valid number (01XXXXXXXXX)'), true);
            return;
        }
        setDialErr('');
        setPadOpen(false);
        setPadNum('');
        startCall({ phone: clean, name: '' });
    };

    const handlePayOverdue = () => {
        if (onPayRenewal) onPayRenewal();
        else router.visit('/call-center/setup?pay=renew');
    };

    const isSip = shell.telephony_mode === 'sip';
    const v5InCall = isSip && ['dialing', 'ringing', 'in_call'].includes(sipState.phase);
    const v5Ended = isSip && sipState.phase === 'ended';
    const v5Incoming = isSip && !v5InCall ? sipState.pendingIncoming : (isSip && sipState.direction === 'in' && sipState.phase === 'ringing' ? sipState : null);
    const hasPackage = Boolean(shell.setup_done || shell.package_name || shell.has_package);
    const gateReason = shell.fee_overdue ? 'fee_overdue' : (shell.minutes_left === 0 && shell.setup_done ? 'no_minutes' : (!shell.setup_done ? 'setup_incomplete' : null));

    const v5EndedSec = sipState.lastResult?.duration_sec || 0;
    const timerText = mockCall
        ? (mockCall.state === 'talking' ? fmtClock(mockCall.sec * 1000) : '0:00')
        : (liveTalking ? fmtClock(Date.now() - sipState.answeredAt) : v5Ended && v5EndedSec > 0 ? fmtClock(v5EndedSec * 1000) : '0:00');

    const closeAllCallUi = () => {
        setModalOpen(false);
        setKeysOpen(false);
        clearPhoneCall();
    };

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

                    {hasPackage && !v5InCall && !v5Ended && !mockCall && (
                        <>
                            <V5Fab
                                visible={hasPackage}
                                connecting={shell.telephony_mode === 'sip' && !sipState.registered}
                                blocked={gateReason === 'no_minutes' || gateReason === 'fee_overdue'}
                                onClick={() => setPadOpen((v) => !v)}
                                title={t('Phone')}
                            />
                            <V5DialPad
                                open={padOpen}
                                onClose={() => setPadOpen(false)}
                                registered={shell.telephony_mode !== 'sip' || sipState.registered}
                                extension={sipState.extension || shell.extension || '101'}
                                gateReason={gateReason}
                                minutesLeft={shell.minutes_left}
                                num={padNum}
                                onNumChange={setPadNum}
                                onDial={dialFromPad}
                                dialing={callBusy}
                                dialError={dialErr}
                                recent={recent}
                                onUpgradeClick={() => router.visit('/call-center/setup')}
                            />
                        </>
                    )}

                    {/* Incoming Call Bar */}
                    {v5Incoming ? (
                        <V5CallBar
                            title={t('Incoming PBX Call')}
                            extension={sipState.extension || shell.extension || '101'}
                            who={`${v5Incoming.name ? `${v5Incoming.name} · ` : ''}${v5Incoming.phone || ''}`}
                            stateLabel={sipState.answerQueued ? t('Connecting…') : t('Incoming')}
                            stateCls="info"
                            timerText="0:00"
                            incoming
                            ringing
                            minimized={minimized}
                            modalOpen={modalOpen}
                            onAnswer={sipState.answerQueued ? undefined : () => {
                                setResolved(false);
                                answerIncoming();
                            }}
                            onEnd={hangupPhone}
                            onAlerts={() => setModalOpen((v) => !v)}
                            onMinimize={() => setMinimized((v) => !v)}
                            endTitle={t('Decline')}
                        />
                    ) : null}

                    {/* Active or Ended SIP Call Bar + Order Modal */}
                    {isSip && (v5InCall || v5Ended) && !v5Incoming ? (
                        <>
                            {modalOpen && customer && (
                                <V5OrderModal
                                    open={modalOpen}
                                    customer={customer}
                                    phone={sipState.phone}
                                    extension={sipState.extension || shell.extension || '101'}
                                    timerText={timerText}
                                    talking={liveTalking}
                                    callEnded={v5Ended}
                                    endedDurationSec={v5EndedSec}
                                    onClose={() => { setModalOpen(false); if (v5Ended) closeAllCallUi(); }}
                                    onEnd={!v5Ended ? hangupPhone : undefined}
                                    resolved={resolved}
                                    onResolve={() => {
                                        setResolved(true);
                                        router.post('/call-center/log', { order_id: customer.order?.id || null, phone: sipState.phone, outcome: 'verified', minutes: 0 }, { preserveScroll: true });
                                    }}
                                    onStatusChange={(oId, nextStatus) => {
                                        router.post('/orders/bulk-status', { ids: [oId], status: nextStatus }, { preserveScroll: true });
                                    }}
                                    onSaveOrderEdit={({ orderId: oId, address, delivery_area, delivery_charge, items }) => {
                                        if (oId) {
                                            router.post(`/orders/${oId}`, { address, delivery_area, delivery_charge, items }, { preserveScroll: true });
                                        }
                                    }}
                                />
                            )}
                            {keysOpen && !v5Ended && (
                                <div className="ccb-dtmf">
                                    {['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'].map((k) => (
                                        <button type="button" key={k} onClick={() => sendDtmfPhone(k)}>{k}</button>
                                    ))}
                                </div>
                            )}
                            <V5CallBar
                                title={t('PBX Call')}
                                extension={sipState.extension || shell.extension || '101'}
                                who={`${sipState.name || customer?.name || ''}${(sipState.name || customer?.name) ? ' · ' : ''}${sipState.phone}`}
                                stateLabel={v5Ended
                                    ? (sipState.lastResult?.outcome === 'busy' ? t('Busy') : sipState.lastResult?.outcome === 'no_answer' ? t('No answer') : t('Call ended'))
                                    : liveTalking ? t('Talking') : sipState.phase === 'ringing' ? t('Ringing') : t('Calling…')}
                                stateCls={liveTalking ? 'ok' : v5Ended ? (sipState.lastResult?.outcome === 'verified' ? 'ok' : 'bad') : 'warn'}
                                timerText={timerText}
                                talking={liveTalking}
                                ringing={sipState.phase === 'ringing' || sipState.phase === 'dialing'}
                                ended={v5Ended}
                                muted={sipState.muted}
                                minimized={minimized}
                                modalOpen={modalOpen}
                                onMute={!v5Ended ? toggleMutePhone : undefined}
                                onEnd={!v5Ended ? hangupPhone : closeAllCallUi}
                                onKeypad={!v5Ended ? () => setKeysOpen((v) => !v) : undefined}
                                onAlerts={() => setModalOpen((v) => !v)}
                                onMinimize={() => setMinimized((v) => !v)}
                                endTitle={v5Ended ? t('Close') : t('End call')}
                            />
                        </>
                    ) : null}

                    {/* Backend non-SIP session mode */}
                    {mockCall ? (
                        <>
                            {modalOpen && customer && (
                                <V5OrderModal
                                    open={modalOpen}
                                    customer={customer}
                                    phone={mockCall.phone}
                                    extension={shell.extension || '101'}
                                    timerText={timerText}
                                    talking={mockCall.state === 'talking'}
                                    onClose={() => setModalOpen(false)}
                                    onEnd={() => finishMockCall(false)}
                                    resolved={resolved}
                                    onResolve={() => setResolved(true)}
                                    onStatusChange={(oId, nextStatus) => router.post('/orders/bulk-status', { ids: [oId], status: nextStatus }, { preserveScroll: true })}
                                />
                            )}
                            <V5CallBar
                                title={t('PBX Call')}
                                extension={shell.extension || '101'}
                                who={`${mockCall.name} · ${mockCall.phone}`}
                                stateLabel={mockCall.state === 'talking' ? t('Talking') : t('Ringing')}
                                stateCls={mockCall.state === 'talking' ? 'ok' : 'warn'}
                                timerText={timerText}
                                talking={mockCall.state === 'talking'}
                                ringing={mockCall.state === 'ringing'}
                                muted={mockCall.mute}
                                minimized={minimized}
                                modalOpen={modalOpen}
                                onMute={mockCall.state === 'talking' ? () => setMockCall((c) => (c ? { ...c, mute: !c.mute } : c)) : undefined}
                                onEnd={() => finishMockCall(false)}
                                onAlerts={() => setModalOpen((v) => !v)}
                                onMinimize={() => setMinimized((v) => !v)}
                                previewActions={mockCall.state === 'ringing' ? (
                                    <button type="button" className="ccb-simpill ccb-hm" onClick={() => finishMockCall(true)}>{t('No answer')}</button>
                                ) : null}
                            />
                        </>
                    ) : null}
                </div>
            </AppLayout>
        </CallCenterCtx.Provider>
    );
}
