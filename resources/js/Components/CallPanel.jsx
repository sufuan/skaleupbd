import { t } from '@/lib/i18n';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { clearPhoneCall, dialWithApp, getPhoneState, hangupPhone, micInfoText, sendDtmfPhone, subscribePhone, toggleMutePhone } from '@/lib/phone';

/**
 * The PBX call panel: opens when staff press Call / Call back on an order.
 *
 * With the calling engine connected, this is a REAL call: the app creates
 * the call (balance hold + record) and the browser phone rings the
 * customer; the outcome and charge come back from the engine itself.
 * Without the engine (or when the live start is refused), the panel falls
 * back to the original behaviour: a timer plus manual outcome logging,
 * which is what moves the order's PBX Calls cell and the reports.
 *
 * target: { id (order id, optional), invoice, name, phone }
 */
const OUTCOMES = [
    { key: 'verified', label: 'Talked', cls: 'ok' },
    { key: 'no_answer', label: 'No answer', cls: '' },
    { key: 'phone_off', label: 'Phone off', cls: '' },
    { key: 'wrong_number', label: 'Wrong number', cls: '' },
    { key: 'failed', label: 'Failed', cls: 'bad' },
];

const phoneSvg = <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z" /></svg>;

function fmtClock(ms) {
    const s = Math.max(0, Math.floor(ms / 1000));
    return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
}

export default function CallPanel({ target, onClose }) {
    const [mode, setMode] = useState('starting'); // starting | live | manual
    const [liveError, setLiveError] = useState('');
    const [st, setSt] = useState(getPhoneState());
    const [keysOpen, setKeysOpen] = useState(false);
    const [seconds, setSeconds] = useState(0);
    const [saving, setSaving] = useState(false);
    const started = useRef(Date.now());
    const closedRef = useRef(false);

    // Try the real call first.
    useEffect(() => {
        let alive = true;
        dialWithApp({ phone: target.phone, orderId: target.id || null, name: target.name || '' })
            .then((r) => {
                if (!alive) return;
                if (r.ok) setMode('live');
                else { setLiveError(r.message || ''); setMode('manual'); }
            })
            .catch(() => { if (alive) setMode('manual'); });
        return () => { alive = false; };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => subscribePhone(setSt), []);

    // Manual-mode timer.
    useEffect(() => {
        if (mode !== 'manual') return undefined;
        const id = setInterval(() => setSeconds(Math.floor((Date.now() - started.current) / 1000)), 500);
        return () => clearInterval(id);
    }, [mode]);

    // Live call finished: show the result briefly, refresh the page data, close.
    useEffect(() => {
        if (mode !== 'live' || st.phase !== 'ended' || !st.lastResult || closedRef.current) return undefined;
        const id = setTimeout(() => {
            closedRef.current = true;
            clearPhoneCall();
            router.reload({ preserveScroll: true });
            onClose();
        }, 1800);
        return () => clearTimeout(id);
    }, [mode, st.phase, st.lastResult, onClose]);

    const close = () => {
        if (mode === 'live' && ['dialing', 'ringing', 'in_call'].includes(st.phase)) hangupPhone();
        if (mode === 'live') clearPhoneCall();
        onClose();
    };

    const save = (outcome) => {
        setSaving(true);
        router.post('/call-center/log', {
            order_id: target.id || null,
            phone: target.phone,
            outcome,
            minutes: Math.max(0, Math.round(seconds / 60)),
        }, { preserveScroll: true, onFinish: () => { setSaving(false); onClose(); } });
    };

    const head = (
        <div className="ccp-head">
            <span className="ccp-avatar">{phoneSvg}</span>
            <span style={{ minWidth: 0 }}>
                <b style={{ display: 'block', fontSize: 15, whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>{target.name || target.phone}</b>
                <span style={{ fontSize: 12.5, color: '#64748B' }}>{target.phone}{target.invoice ? ` · ${target.invoice}` : ''}</span>
            </span>
            <span className="ccp-live"><span className="ccp-dot" />{mode === 'live' ? t('Live call') : t('On call')}</span>
        </div>
    );

    // A stray tap on the dimmed backdrop must never kill a live call
    // (owner, 2026-12-02: one wrong tap made the panel and the call
    // vanish, and the next dial was refused as "already on a call").
    // While a session is live the backdrop is inert; the End call and
    // Cancel buttons remain the way out.
    const liveActive = mode === 'live' && ['dialing', 'ringing', 'in_call'].includes(st.phase);

    return (
        <div className="ccp-overlay" onClick={liveActive ? undefined : close}>
            <div className="ccp-panel" onClick={(e) => e.stopPropagation()}>
                {head}

                {mode === 'starting' && (
                    <>
                        <div className="ccp-timer">--:--</div>
                        <div className="ccp-sub">{t('Connecting the call...')}</div>
                        <button className="ccp-end" onClick={close}>{t('Cancel')}</button>
                    </>
                )}

                {mode === 'live' && st.phase !== 'ended' && (
                    <>
                        <div className="ccp-timer">{st.phase === 'in_call' && st.answeredAt ? fmtClock(Date.now() - st.answeredAt) : '00:00'}</div>
                        <div className="ccp-sub">
                            {st.phase === 'dialing' && t('Dialing...')}
                            {st.phase === 'ringing' && t('Ringing...')}
                            {st.phase === 'in_call' && <>{t('In call')} · <span style={{ color: '#16A34A', fontWeight: 600 }}>{t('Signal GOOD')}</span></>}
                        </div>
                        {st.micInfo && <div className="ccp-sub" style={{ fontSize: 11 }}>{micInfoText(st.micInfo)}</div>}
                        <div className="ccp-row">
                            <button type="button" className={`ccp-mini ${st.muted ? 'on' : ''}`} onClick={toggleMutePhone}>{st.muted ? t('Unmute') : t('Mute')}</button>
                            <button type="button" className={`ccp-mini ${keysOpen ? 'on' : ''}`} onClick={() => setKeysOpen(!keysOpen)}>{t('Keypad')}</button>
                            <button type="button" className="ccp-mini red" onClick={() => hangupPhone()}>{t('End call')}</button>
                        </div>
                        {keysOpen && (
                            <div className="ccp-keys">
                                {['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'].map((k) => (
                                    <button type="button" key={k} onClick={() => sendDtmfPhone(k)}>{k}</button>
                                ))}
                            </div>
                        )}
                    </>
                )}

                {mode === 'live' && st.phase === 'ended' && (
                    <div className="ccp-note">
                        <b>{t('Call ended')}</b>
                        {st.lastResult && <div style={{ marginTop: 4 }}>{st.lastResult.outcome_label}{st.lastResult.charge > 0 ? ` · ৳${Number(st.lastResult.charge).toFixed(2)}` : ''}</div>}
                    </div>
                )}

                {mode === 'manual' && (
                    <>
                        <div className="ccp-timer">{fmtClock(seconds * 1000)}</div>
                        <div className="ccp-sub">{t('Calling via PBX')} · <span style={{ color: '#16A34A', fontWeight: 600 }}>{t('Signal GOOD')}</span></div>
                        {liveError && <div className="ccp-note">{liveError} {t('You can still log the call below.')}</div>}
                        <a className="ccp-dial" href={`tel:${target.phone}`}>{t('Open phone dialer')}</a>
                        <div className="ccp-outcomes">
                            {OUTCOMES.map((o) => (
                                <button key={o.key} className={`ccp-out ${o.cls}`} disabled={saving} onClick={() => save(o.key)}>{t(o.label)}</button>
                            ))}
                        </div>
                        <button className="ccp-end" disabled={saving} onClick={onClose}>{t('End call without saving')}</button>
                    </>
                )}
            </div>
        </div>
    );
}
