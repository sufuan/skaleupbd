import { t } from '@/lib/i18n';
import { useEffect, useRef, useState } from 'react';
import { answerIncoming, clearPhoneCall, dialWithApp, ensurePhone, getPhoneState, hangupPhone, micInfoText, sendDtmfPhone, setPhoneAudio, subscribePhone, toggleMutePhone } from '@/lib/phone';

const phoneSvg = <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z" /></svg>;
const muteSvg = <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z" /><path d="M19 10v2a7 7 0 0 1-14 0v-2" /><path d="M12 19v4" /></svg>;
const endSvg = <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" style={{ transform: 'rotate(135deg)' }}><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z" /></svg>;

function useTimer(running, from) {
    const [, force] = useState(0);
    useEffect(() => {
        if (!running || !from) return undefined;
        const id = setInterval(() => force((x) => x + 1), 500);
        return () => clearInterval(id);
    }, [running, from]);
    if (!from) return '00:00';
    const s = Math.max(0, Math.floor((Date.now() - from) / 1000));
    return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
}

/**
 * The seat holder's global phone furniture: the dial pad (bottom right),
 * the incoming-call popup with the caller's shop history, and the live
 * call bar for calls started from the pad or answered from the popup.
 * Order calls render inside CallPanel instead (same underlying phone).
 */
export default function PhoneHost() {
    const [st, setSt] = useState(getPhoneState());
    const [padOpen, setPadOpen] = useState(false);
    const [num, setNum] = useState('');
    const [hostCall, setHostCall] = useState(false);
    const [dialErr, setDialErr] = useState('');
    const audioRef = useRef(null);
    const timer = useTimer(st.phase === 'in_call', st.answeredAt);

    useEffect(() => subscribePhone(setSt), []);
    useEffect(() => { ensurePhone(); }, []);
    // Callback ref, not a one-shot effect: the not-ready branch and the
    // ready branch render DIFFERENT audio elements, and the old code
    // registered only the first one - after the swap, remote audio was
    // played into a detached element and the browser stayed silent on
    // every call (owner's two-phone test, 2026-12-03). A callback ref
    // re-registers whichever element is actually mounted.
    const setAudioRef = (el) => { audioRef.current = el; setPhoneAudio(el); };

    if (!st.ready) return <audio ref={setAudioRef} autoPlay style={{ display: 'none' }} />;

    const inCall = ['dialing', 'ringing', 'in_call'].includes(st.phase);
    const incoming = st.direction === 'in' && st.phase === 'ringing';

    const dial = async () => {
        setDialErr('');
        const r = await dialWithApp({ phone: num.trim() });
        if (!r.ok) { setDialErr(r.message); return; }
        setHostCall(true);
        setPadOpen(false);
    };

    return (
        <>
            <audio ref={setAudioRef} autoPlay style={{ display: 'none' }} />

            {!inCall && st.phase !== 'ended' && (
                <>
                    <button type="button" className={`phn-fab ${st.registered ? '' : 'off'}`} title={st.registered ? t('Phone') : t('Phone is connecting')} onClick={() => setPadOpen(!padOpen)}>{phoneSvg}</button>
                    {padOpen && (
                        <div className="phn-pad">
                            <h4>{t('Call any number')}</h4>
                            <input className="phn-num" value={num} onChange={(e) => setNum(e.target.value.replace(/[^0-9+]/g, ''))} placeholder="01XXXXXXXXX" inputMode="tel" />
                            <div className="phn-keys">
                                {['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'].map((k) => (
                                    <button type="button" key={k} onClick={() => setNum((n) => (n + k).slice(0, 15))}>{k}</button>
                                ))}
                            </div>
                            {dialErr && <p className="sm" style={{ color: '#B42318', marginBottom: 8 }}>{dialErr}</p>}
                            <button type="button" className="phn-call" disabled={num.replace(/\D/g, '').length < 11} onClick={dial}>{t('Call')}</button>
                            {!st.registered && <p className="sm mut" style={{ marginTop: 8 }}>{t('Phone is connecting...')}</p>}
                        </div>
                    )}
                </>
            )}

            {incoming && (
                <div className="phn-pop">
                    <h4>{t('Incoming call')}</h4>
                    <div className="who">{st.incomingInfo?.name || t('Unknown caller')}</div>
                    <div className="num">{st.phone}</div>
                    {st.incomingInfo?.match && (
                        <>
                            <div className="stats">
                                <span>{t('Orders')}: <b>{st.incomingInfo.stats.orders}</b></span>
                                <span>{t('Delivered')}: <b>{st.incomingInfo.stats.delivered}</b></span>
                                <span>{t('Cancelled')}: <b>{st.incomingInfo.stats.cancelled}</b></span>
                                {st.incomingInfo.stats.success_rate !== null && <span>{t('Success')}: <b>{st.incomingInfo.stats.success_rate}%</b></span>}
                            </div>
                            {(st.incomingInfo.orders || []).slice(0, 3).map((o) => (
                                <div className="ord" key={o.id}><span>#{o.invoice} · {t(o.status)}</span><b>৳{Number(o.total).toLocaleString()}</b></div>
                            ))}
                        </>
                    )}
                    <div className="row">
                        <button type="button" className="ans" onClick={() => { setHostCall(true); answerIncoming(); }}>{t('Answer')}</button>
                        <button type="button" className="rej" onClick={() => hangupPhone()}>{t('Reject')}</button>
                    </div>
                </div>
            )}

            {inCall && hostCall && !incoming && (
                <div className="phn-bar">
                    <span className="who"><b>{st.name || st.phone}</b><span>{st.phase === 'in_call' ? t('In call') : st.phase === 'ringing' ? t('Ringing') : t('Dialing')}</span>{st.micInfo && <span>{micInfoText(st.micInfo)}</span>}</span>
                    <span className="tm">{st.phase === 'in_call' ? timer : '00:00'}</span>
                    {st.phase === 'in_call' && ['1', '2', '3'].map((d) => (
                        <button type="button" key={d} title={`DTMF ${d}`} onClick={() => sendDtmfPhone(d)}>{d}</button>
                    ))}
                    <button type="button" className={st.muted ? 'on' : ''} title={t('Mute')} onClick={toggleMutePhone}>{muteSvg}</button>
                    <button type="button" className="end" title={t('End call')} onClick={hangupPhone}>{endSvg}</button>
                </div>
            )}

            {st.phase === 'ended' && hostCall && (
                <div className="phn-bar">
                    <span className="who"><b>{t('Call ended')}</b><span>{st.lastResult?.outcome_label ? `${st.lastResult.outcome_label}${st.lastResult.charge > 0 ? ` · ৳${Number(st.lastResult.charge).toFixed(2)}` : ''}` : t('Ended')}</span></span>
                    <button type="button" onClick={() => { setHostCall(false); clearPhoneCall(); }}>✕</button>
                </div>
            )}
        </>
    );
}
