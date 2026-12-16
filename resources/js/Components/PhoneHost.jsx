import { t } from '@/lib/i18n';
import { useCallback, useEffect, useRef, useState } from 'react';
import { answerIncoming, clearPhoneCall, dialWithApp, ensurePhone, getPhoneState, hangupPhone, sendDtmfPhone, setPhoneAudio, subscribePhone, toggleMutePhone } from '@/lib/phone';
import { CallBar, OrderCallModal, fmtClock } from '@/Components/CallPanel';
import { router } from '@inertiajs/react';

/**
 * Global PBX phone, exact per CallCenter Prototype v5:
 * green FAB, "PBX Phone" dial pad (Ready to receive · Extension,
 * Keypad/Recent tabs, lettered round keys, Clear / green Call /
 * Backspace), incoming bottom bar (Incoming PBX Call, extension,
 * Incoming pill, 0:00, GOOD, Answer/Decline), in-call bottom bar +
 * auto-open order modal. Timer counts only after answer (owner rule).
 */
const phoneSvg = <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z" /></svg>;
const KEYS = [
    ['1', ''], ['2', 'ABC'], ['3', 'DEF'], ['4', 'GHI'], ['5', 'JKL'], ['6', 'MNO'],
    ['7', 'PQRS'], ['8', 'TUV'], ['9', 'WXYZ'], ['*', ''], ['0', '+'], ['#', ''],
];

export default function PhoneHost() {
    const [st, setSt] = useState(getPhoneState());
    // Pad state survives remounts (Inertia navigation / outside tap):
    // number typed is never lost.
    const [padOpen, setPadOpenState] = useState(() => sessionStorage.getItem('ccb-pad') === '1');
    const setPadOpen = (v) => { setPadOpenState(v); sessionStorage.setItem('ccb-pad', v ? '1' : '0'); };
    const [tab, setTab] = useState('keypad');
    const [num, setNumState] = useState(() => sessionStorage.getItem('ccb-num') || '');
    const setNum = (v) => setNumState((prev) => { const n = typeof v === 'function' ? v(prev) : v; sessionStorage.setItem('ccb-num', n); return n; });
    const [dialing, setDialing] = useState(false);
    const [recent, setRecent] = useState([]);
    const [hostCall, setHostCall] = useState(false);
    const [dialErr, setDialErr] = useState('');
    const [keysOpen, setKeysOpen] = useState(false);
    const [modalOpen, setModalOpen] = useState(false);
    const [customer, setCustomer] = useState(null);
    const [resolved, setResolved] = useState(false);
    const audioRef = useRef(null);

    useEffect(() => subscribePhone(setSt), []);
    useEffect(() => { ensurePhone(); }, []);
    // Stable ref: an inline callback re-registers the audio
    // element on every render (the 500ms call-timer tick), which
    // reset its srcObject and silenced answered calls.
    const setAudioRef = useCallback((el) => { audioRef.current = el; if (el) setPhoneAudio(el); }, []);

    const talking = st.phase === 'in_call' && !!st.answeredAt;
    const [, setTick] = useState(0);
    useEffect(() => {
        if (!talking) return undefined;
        const id = setInterval(() => setTick((x) => x + 1), 500);
        return () => clearInterval(id);
    }, [talking]);

    useEffect(() => {
        if (padOpen && tab === 'recent') {
            fetch('/call-center/recent', { headers: { Accept: 'application/json' } })
                .then((r) => r.json()).then((b) => setRecent(b.rows || [])).catch(() => {});
        }
    }, [padOpen, tab]);

    // Customer + order auto-load for the number on the call.
    const callPhone = st.phone || st.pendingIncoming?.phone || '';
    useEffect(() => {
        if (!hostCall || !callPhone) return;
        fetch(`/call-center/incoming?phone=${encodeURIComponent(callPhone)}`, { headers: { Accept: 'application/json' } })
            .then((r) => r.json()).then(setCustomer).catch(() => {});
    }, [hostCall, callPhone]);
    useEffect(() => { if (talking && hostCall) setModalOpen(true); }, [talking, hostCall]);

    const pending = !['dialing', 'ringing', 'in_call'].includes(st.phase) ? st.pendingIncoming : null;
    const pendingBar = pending && (
        <CallBar
            title={t('Incoming PBX Call')} extension={st.extension}
            who={`${pending.name ? `${pending.name} · ` : ''}${pending.phone || ''}`}
            stateLabel={st.answerQueued ? t('Connecting…') : t('Incoming')} stateCls="info" timerText="0:00"
            onAnswer={st.answerQueued ? undefined : () => { setHostCall(true); setResolved(false); answerIncoming(); }}
            onEnd={() => hangupPhone()} endTitle={t('Decline')}
        />
    );

    if (!st.ready) return <><audio ref={setAudioRef} autoPlay style={{ display: 'none' }} />{pendingBar}</>;

    const inCall = ['dialing', 'ringing', 'in_call'].includes(st.phase);
    const incoming = st.direction === 'in' && st.phase === 'ringing';
    const timerText = talking ? fmtClock(Date.now() - st.answeredAt) : '0:00';
    const who = `${st.name || customer?.name || st.incomingInfo?.name || ''}${(st.name || customer?.name || st.incomingInfo?.name) ? ' · ' : ''}${st.phone}`;

    const dial = async (phone) => {
        if (dialing) return;
        setDialing(true);
        setDialErr(st.registered ? '' : t('Phone is connecting...'));
        const r = await dialWithApp({ phone: String(phone).trim() });
        setDialing(false);
        if (!r.ok) { setDialErr(r.message); return; }
        setHostCall(true);
        setPadOpen(false);
        setResolved(false);
    };

    return (
        <>
            <audio ref={setAudioRef} autoPlay style={{ display: 'none' }} />

            {!inCall && st.phase !== 'ended' && (
                <>
                    <button type="button" className={`phn-fab ccb-fab ${st.registered ? '' : 'off'}`} title={st.registered ? t('Phone') : t('Phone is connecting')} onClick={() => setPadOpen(!padOpen)}>{phoneSvg}</button>
                    {padOpen && (
                        <div className="ccb-pad">
                            <div className="ccb-padhead"><b>PBX Phone</b><button type="button" className="ccb-x" onClick={() => setPadOpen(false)} aria-label={t('Close')}>×</button></div>
                            <div className={`ccb-ready ${st.registered ? '' : 'off'}`}>
                                <span className="ccb-dot" />{st.registered ? t('Ready to receive') : t('Phone is connecting...')}{st.extension && <> · {t('Extension')} {st.extension}</>}
                            </div>
                            <div className="ccb-tabs">
                                <button type="button" className={tab === 'keypad' ? 'on' : ''} onClick={() => setTab('keypad')}>▦ {t('Keypad')}</button>
                                <button type="button" className={tab === 'recent' ? 'on' : ''} onClick={() => setTab('recent')}>◷ {t('Recent')}</button>
                            </div>
                            {tab === 'keypad' ? (
                                <>
                                    <input className="ccb-num" value={num} onChange={(e) => setNum(e.target.value.replace(/[^0-9+*#]/g, ''))} placeholder="01XXXXXXXXX" inputMode="tel" />
                                    <div className="ccb-keys">
                                        {KEYS.map(([k, sub]) => (
                                            <button type="button" key={k} onClick={() => setNum((n) => (n + k).slice(0, 15))}>
                                                <b>{k}</b>{sub && <small>{sub}</small>}
                                            </button>
                                        ))}
                                    </div>
                                    {dialErr && <p className="ccb-err">{dialErr}</p>}
                                    <div className="ccb-padfoot">
                                        <button type="button" className="ccb-clear" onClick={() => setNum('')}>{t('Clear')}</button>
                                        <button type="button" className="ccb-callbtn" disabled={dialing || num.replace(/\D/g, '').length < 11} onClick={() => dial(num)} aria-label={t('Call')}>{phoneSvg}</button>
                                        <button type="button" className="ccb-back" onClick={() => setNum((n) => n.slice(0, -1))} aria-label={t('Backspace')}>
                                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round"><path d="M21 5H9l-6 7 6 7h12a1 1 0 0 0 1-1V6a1 1 0 0 0-1-1z" /><path d="m12 9 6 6M18 9l-6 6" /></svg>
                                        </button>
                                    </div>
                                    <p className="ccb-helper">{t('Bangladesh mobile number — type or paste, then press call.')}</p>
                                </>
                            ) : (
                                <div className="ccb-recent">
                                    {recent.length === 0 && <p className="ccb-helper">{t('No recent calls yet.')}</p>}
                                    {recent.map((r) => (
                                        <button type="button" key={r.phone} onClick={() => dial(r.phone)}>
                                            <b>{r.name || t('Unknown')}</b>
                                            <span>{r.phone} · {r.time}</span>
                                        </button>
                                    ))}
                                    {dialErr && <p className="ccb-err">{dialErr}</p>}
                                </div>
                            )}
                        </div>
                    )}
                </>
            )}

            {pendingBar}

            {incoming && (
                <CallBar
                    title={t('Incoming PBX Call')} extension={st.extension} who={who}
                    stateLabel={t('Incoming')} stateCls="info" timerText="0:00"
                    onAnswer={() => { setHostCall(true); setResolved(false); answerIncoming(); }}
                    onEnd={() => hangupPhone()} endTitle={t('Decline')}
                />
            )}

            {inCall && hostCall && !incoming && (
                <>
                    {modalOpen && customer && (
                        <OrderCallModal
                            customer={customer} phone={st.phone} extension={st.extension}
                            timerText={timerText} talking={talking}
                            onClose={() => setModalOpen(false)}
                            onEnd={() => hangupPhone()}
                            resolved={resolved}
                            onResolve={() => { setResolved(true); router.post('/call-center/log', { order_id: customer.order?.id || null, phone: st.phone, outcome: 'verified', minutes: 0 }, { preserveScroll: true }); }}
                        />
                    )}
                    {keysOpen && (
                        <div className="ccb-dtmf">
                            {['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'].map((k) => (
                                <button type="button" key={k} onClick={() => sendDtmfPhone(k)}>{k}</button>
                            ))}
                        </div>
                    )}
                    <CallBar
                        title={t('PBX Call')} extension={st.extension} who={who}
                        stateLabel={talking ? t('Talking') : st.phase === 'ringing' ? t('Ringing') : t('Calling…')}
                        stateCls={talking ? 'ok' : 'warn'} timerText={timerText}
                        muted={st.muted} onMute={toggleMutePhone}
                        onEnd={() => hangupPhone()}
                        onKeypad={() => setKeysOpen(!keysOpen)}
                        onAlerts={() => setModalOpen(!modalOpen)}
                        onMinimize={() => setModalOpen(false)}
                    />
                </>
            )}

            {st.phase === 'ended' && hostCall && (
                <div className="ccb-bar">
                    <span className="ccb-main">
                        <span className="ccb-top"><b>{t('Call ended')}</b></span>
                        <span className="ccb-sub"><span>{st.lastResult?.outcome_label ? `${st.lastResult.outcome_label}${st.lastResult.charge > 0 ? ` · ৳${Number(st.lastResult.charge).toFixed(2)}` : ''}` : t('Ended')}</span></span>
                    </span>
                    <span className="ccb-actions"><button type="button" className="ccb-btn" onClick={() => { setHostCall(false); setModalOpen(false); clearPhoneCall(); }}>✕</button></span>
                </div>
            )}
        </>
    );
}
