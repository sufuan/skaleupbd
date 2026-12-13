import { t } from '@/lib/i18n';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { clearPhoneCall, dialWithApp, getPhoneState, hangupPhone, micInfoText, sendDtmfPhone, subscribePhone, toggleMutePhone } from '@/lib/phone';

/**
 * In-call UI, exact per CallCenter Prototype v5 (gap report 2026-12-13):
 * bottom call bar (grip, PBX Call, extension pill, name · number, state
 * pill, timer, signal GOOD, Mute / End call / Keypad / Alerts / Minimize)
 * plus the order modal that auto-opens when the call connects (missed
 * alert + Resolve, customer, items, delivery/COD, PBX call history with
 * recordings, Confirm order / Change / Cancel order).
 * Owner rule kept over prototype: timer counts only after answer;
 * before that the pill says Calling…/Ringing and timer stays 0:00.
 */

const OUTCOMES = [
    { key: 'verified', label: 'Talked', cls: 'ok' },
    { key: 'no_answer', label: 'No answer', cls: '' },
    { key: 'phone_off', label: 'Phone off', cls: '' },
    { key: 'wrong_number', label: 'Wrong number', cls: '' },
    { key: 'failed', label: 'Failed', cls: 'bad' },
];

const I = {
    phone: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z" /></svg>,
    end: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" style={{ transform: 'rotate(135deg)' }}><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z" /></svg>,
    mic: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z" /><path d="M19 10v2a7 7 0 0 1-14 0v-2" /><path d="M12 19v4" /></svg>,
    keypad: <svg width="17" height="17" viewBox="0 0 24 24" fill="currentColor"><circle cx="5" cy="5" r="1.6" /><circle cx="12" cy="5" r="1.6" /><circle cx="19" cy="5" r="1.6" /><circle cx="5" cy="12" r="1.6" /><circle cx="12" cy="12" r="1.6" /><circle cx="19" cy="12" r="1.6" /><circle cx="5" cy="19" r="1.6" /><circle cx="12" cy="19" r="1.6" /><circle cx="19" cy="19" r="1.6" /></svg>,
    bell: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9" /><path d="M13.73 21a2 2 0 0 1-3.46 0" /></svg>,
    grip: <svg width="14" height="20" viewBox="0 0 14 20" fill="currentColor"><circle cx="4" cy="4" r="1.4" /><circle cx="10" cy="4" r="1.4" /><circle cx="4" cy="10" r="1.4" /><circle cx="10" cy="10" r="1.4" /><circle cx="4" cy="16" r="1.4" /><circle cx="10" cy="16" r="1.4" /></svg>,
    wifi: <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round"><path d="M5 12.55a11 11 0 0 1 14.08 0" /><path d="M1.42 9a16 16 0 0 1 21.16 0" /><path d="M8.53 16.11a6 6 0 0 1 6.95 0" /><circle cx="12" cy="20" r="1" fill="currentColor" /></svg>,
    pin: <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z" /><circle cx="12" cy="10" r="3" /></svg>,
    truck: <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><rect x="1" y="5" width="13" height="12" rx="1" /><path d="M14 9h4l3 3v5h-7z" /><circle cx="6" cy="19" r="1.8" /><circle cx="17" cy="19" r="1.8" /></svg>,
    headset: <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M3 18v-6a9 9 0 0 1 18 0v6" /><path d="M21 19a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3zM3 19a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2H3z" /></svg>,
    wa: <svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm5.2 14.2c-.2.6-1.3 1.2-1.8 1.2-.5.1-1 .2-3.4-.7-2.9-1.2-4.7-4.1-4.9-4.3-.1-.2-1.1-1.5-1.1-2.9s.7-2 1-2.3c.2-.3.5-.3.7-.3h.5c.2 0 .4 0 .6.5l.9 2.1c.1.2.1.4 0 .6l-.4.6-.4.5c-.1.1-.3.3-.1.6.2.3.8 1.3 1.7 2.1 1.2 1.1 2.2 1.4 2.5 1.6.3.1.5.1.7-.1l1-1.2c.2-.3.4-.2.7-.1l2.1 1c.3.2.5.3.6.4 0 .1 0 .7-.2 1.1z" /></svg>,
};

export function fmtClock(ms) {
    const s = Math.max(0, Math.floor(ms / 1000));
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}
const money = (v) => `৳${Number(v || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`;
const durText = (sec) => `${Math.floor(sec / 60)}m ${sec % 60}s`;

/** Bottom call bar (prototype). stateLabel/timerText from caller. */
export function CallBar({ title, extension, who, stateLabel, stateCls, timerText, muted, onMute, onEnd, onAnswer, onKeypad, onAlerts, onMinimize, endTitle }) {
    return (
        <div className="ccb-bar" role="region" aria-label={title}>
            <span className="ccb-grip">{I.grip}</span>
            <span className="ccb-ic">{I.phone}</span>
            <span className="ccb-main">
                <span className="ccb-top"><b>{title}</b>{extension && <span className="ccb-ext">{extension}</span>}<span className="ccb-who">{who}</span></span>
                <span className="ccb-sub">
                    <span className={`ccb-pill ${stateCls || ''}`}>{stateLabel}</span>
                    <span className="ccb-timer">{timerText}</span>
                    <span className="ccb-bars" aria-hidden="true"><i /><i /><i /><i /><i /></span>
                    <span className="ccb-good">GOOD</span>
                </span>
            </span>
            <span className="ccb-actions">
                {onMute && <button type="button" className={`ccb-btn ${muted ? 'on' : ''}`} title={muted ? t('Unmute') : t('Mute')} aria-label={t('Mute')} onClick={onMute}>{I.mic}</button>}
                {onAnswer && <button type="button" className="ccb-btn answer" title={t('Answer')} aria-label={t('Answer')} onClick={onAnswer}>{I.phone}</button>}
                {onEnd && <button type="button" className="ccb-btn end" title={endTitle || t('End call')} aria-label={t('End call')} onClick={onEnd}>{I.end}</button>}
                {onKeypad && <button type="button" className="ccb-btn" title={t('Keypad')} aria-label={t('Keypad')} onClick={onKeypad}>{I.keypad}</button>}
                {onAlerts && <button type="button" className="ccb-btn" title={t('Alerts')} aria-label={t('Alerts')} onClick={onAlerts}>{I.bell}</button>}
                {onMinimize && <button type="button" className="ccb-btn" title={t('Minimize')} aria-label={t('Minimize')} onClick={onMinimize}>−</button>}
            </span>
        </div>
    );
}

/** Order modal (prototype), real customer/order/history data. */
export function OrderCallModal({ customer, phone, extension, timerText, talking, onClose, onEnd, onResolve, resolved, footerExtra }) {
    const [status, setStatus] = useState(customer?.order?.status || '');
    useEffect(() => { setStatus(customer?.order?.status || ''); }, [customer?.order?.id, customer?.order?.status]);
    if (!customer) return null;
    const o = customer.order;
    const setOrderStatus = (s) => {
        if (!o) return;
        setStatus(s);
        router.post('/orders/bulk-status', { ids: [o.id], status: s }, { preserveScroll: true });
    };
    return (
        <div className="ccb-overlay">
            <div className="ccb-modal" role="dialog" aria-modal="true">
                <div className="ccb-mhead">
                    <b>{o ? `${t('Web Order')} #${o.invoice}` : (customer.name || phone)}</b>
                    {o && <span className="ccb-statuspill">{t(o.status)}</span>}
                    <button type="button" className="ccb-x" onClick={onClose} aria-label={t('Close')}>×</button>
                </div>
                {o && <div className="ccb-msub"><span className="ccb-src">{o.source || t('Website')}</span> {o.date}</div>}

                {customer.missed_count > 0 && !resolved && (
                    <div className="ccb-alert">
                        <b>{customer.missed_count} {t('missed calls from this customer')}</b>
                        <span>{t('Not resolved yet.')}</span>
                        <button type="button" onClick={onResolve}>{t('Resolve')}</button>
                    </div>
                )}

                <div className="ccb-card">
                    <div className="ccb-label">{t('CUSTOMER')}</div>
                    <b className="ccb-cname">{customer.name || t('Unknown caller')}</b>
                    <div className="ccb-crow">
                        <span>{phone}</span>
                        <a className="ccb-cicon blue" href={`tel:${phone}`} title={t('Call')}>{I.phone}</a>
                        <a className="ccb-cicon green" href={`https://wa.me/${String(phone).replace(/\D/g, '').replace(/^0/, '880')}`} target="_blank" rel="noreferrer" title="WhatsApp">{I.wa}</a>
                        <span className="ccb-livepill">◷ {timerText}</span>
                        {onEnd && <button type="button" className="ccb-cicon red" onClick={onEnd} title={t('End call')}>{I.end}</button>}
                    </div>
                    {customer.address && <div className="ccb-addr">{I.pin} {customer.address}</div>}
                    {customer.stats && <div className="ccb-addr">{customer.stats.orders} {t('orders')} · {customer.stats.delivered} {t('delivered')}{customer.stats.success_rate !== null && <> · {t('Success')} {customer.stats.success_rate}%</>}</div>}
                </div>

                <div className="ccb-greenbar">{I.wifi} PBX Call {extension && <span className="ccb-ext">{extension}</span>}<span className="ccb-greenright">● {talking ? t('Talking') : t('Calling…')} · {timerText}</span></div>

                {o && (
                    <>
                        <div className="ccb-card">
                            <div className="ccb-label">{t('ORDER ITEMS')}</div>
                            {o.items.map((it, i) => (
                                <div className="ccb-item" key={i}>
                                    <span className="ccb-thumb">{(it.name || '?').trim().charAt(0).toUpperCase()}</span>
                                    <span className="ccb-imain"><b>{it.name}</b><small>× {it.qty}{it.sku ? ` · ${it.sku}` : ''}</small></span>
                                    <b>{money(it.price * it.qty)}</b>
                                </div>
                            ))}
                        </div>
                        <div className="ccb-card">
                            <div className="ccb-label">{t('DELIVERY')}</div>
                            <div className="ccb-drow"><span>{t('Delivery area')}</span><b>{I.truck} {o.delivery_area || '—'}</b></div>
                            <div className="ccb-drow"><span>{t('Delivery charge')}</span><b>{money(o.delivery_charge)}</b></div>
                            <div className="ccb-drow total"><span>{t('Total · COD')}</span><b>{money(o.total)}</b></div>
                        </div>
                    </>
                )}

                {(customer.call_history || []).length > 0 && (
                    <div className="ccb-card">
                        <div className="ccb-histhead">{I.headset} {t('PBX Call History')} <span className="ccb-count">{customer.call_history.length}</span></div>
                        {customer.call_history.map((h) => (
                            <div className={`ccb-hist ${h.outcome === 'verified' ? 'ok' : 'bad'}`} key={h.id}>
                                <div className="ccb-hrow">
                                    <span className={`ccb-hpill ${h.outcome === 'verified' ? 'ok' : 'bad'}`}>{h.outcome === 'verified' ? '✓ ' : '◷ '}{h.outcome_label}</span>
                                    {extension && <span className="ccb-ext">{extension}</span>}
                                    <span className="ccb-ext">{t('Browser phone')}</span>
                                    <b>{h.staff || ''}</b>
                                </div>
                                <div className="ccb-htime">{h.time}</div>
                                <div className="ccb-hdur">{t('Call time')} {durText(h.duration_sec)}
                                    {h.has_recording && <audio controls preload="none" src={`/call-center/call/${h.id}/recording`} />}
                                </div>
                            </div>
                        ))}
                    </div>
                )}

                {footerExtra}
                {o && (
                    <div className="ccb-foot">
                        <button type="button" className="ccb-confirm" onClick={() => setOrderStatus('Processing')}>✓ {t('Confirm order')}</button>
                        <a className="ccb-change" href={`/orders/${o.id}`}>✎ {t('Change')}</a>
                        <button type="button" className="ccb-cancel" onClick={() => setOrderStatus('Cancelled')}>× {t('Cancel order')}</button>
                        <select className="ccb-statussel" value={status} onChange={(e) => setOrderStatus(e.target.value)} aria-label={t('Order status')}>
                            {status === 'Pending' && <option value="Pending">{t('Pending')}</option>}
                            {['Processing', 'Shipped', 'Delivered', 'Returned', 'Cancelled'].map((s) => <option key={s} value={s}>{t(s)}</option>)}
                        </select>
                    </div>
                )}
            </div>
        </div>
    );
}

export default function CallPanel({ target, onClose }) {
    const [mode, setMode] = useState('starting');
    const [liveError, setLiveError] = useState('');
    const [st, setSt] = useState(getPhoneState());
    const [keysOpen, setKeysOpen] = useState(false);
    const [modalOpen, setModalOpen] = useState(false);
    const [seconds, setSeconds] = useState(0);
    const [saving, setSaving] = useState(false);
    const [customer, setCustomer] = useState(null);
    const [resolved, setResolved] = useState(false);
    const started = useRef(Date.now());
    const closedRef = useRef(false);

    useEffect(() => {
        const q = new URLSearchParams({ phone: target.phone });
        if (target.id) q.set('order_id', target.id);
        fetch(`/call-center/incoming?${q}`, { headers: { Accept: 'application/json' } })
            .then((r) => r.json()).then(setCustomer).catch(() => {});
    }, [target.phone, target.id]);

    useEffect(() => {
        let alive = true;
        dialWithApp({ phone: target.phone, orderId: target.id || null, name: target.name || '' })
            .then((r) => { if (!alive) return; if (r.ok) setMode('live'); else { setLiveError(r.message || ''); setMode('manual'); } })
            .catch(() => { if (alive) setMode('manual'); });
        return () => { alive = false; };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => subscribePhone(setSt), []);
    useEffect(() => {
        if (mode !== 'manual') return undefined;
        const id = setInterval(() => setSeconds(Math.floor((Date.now() - started.current) / 1000)), 500);
        return () => clearInterval(id);
    }, [mode]);

    const [, setTick] = useState(0);
    const talking = mode === 'live' && st.phase === 'in_call' && !!st.answeredAt;
    useEffect(() => {
        if (!talking) return undefined;
        const id = setInterval(() => setTick((x) => x + 1), 500);
        return () => clearInterval(id);
    }, [talking]);

    // Order modal auto-opens when connected (prototype).
    useEffect(() => { if (talking || mode === 'manual') setModalOpen(true); }, [talking, mode]);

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
            order_id: target.id || null, phone: target.phone, outcome,
            minutes: Math.max(0, Math.round(seconds / 60)),
        }, { preserveScroll: true, onFinish: () => { setSaving(false); onClose(); } });
    };
    const resolve = () => {
        setResolved(true);
        router.post('/call-center/log', { order_id: target.id || null, phone: target.phone, outcome: 'verified', minutes: 0 }, { preserveScroll: true });
    };

    const timerText = talking ? fmtClock(Date.now() - st.answeredAt) : '0:00';
    const stateLabel = mode === 'starting' ? t('Calling…')
        : mode === 'manual' ? t('Ringing')
            : st.phase === 'ended' ? t('Call ended')
                : talking ? t('Talking') : st.phase === 'ringing' ? t('Ringing') : t('Calling…');
    const who = `${target.name || customer?.name || ''}${(target.name || customer?.name) ? ' · ' : ''}${target.phone}`;

    return (
        <>
            {modalOpen && customer && (
                <OrderCallModal
                    customer={customer} phone={target.phone} extension={st.extension}
                    timerText={timerText} talking={talking}
                    onClose={() => setModalOpen(false)}
                    onEnd={mode === 'live' ? () => hangupPhone() : undefined}
                    onResolve={resolve} resolved={resolved}
                    footerExtra={mode === 'manual' ? (
                        <div className="ccb-manual">
                            {liveError && <div className="ccb-note">{liveError} {t('You can still log the call below.')}</div>}
                            <a className="ccb-dial" href={`tel:${target.phone}`}>{t('Open phone dialer')}</a>
                            <div className="ccb-outcomes">
                                {OUTCOMES.map((o) => <button key={o.key} className={`ccb-out ${o.cls}`} disabled={saving} onClick={() => save(o.key)}>{t(o.label)}</button>)}
                            </div>
                            <button className="ccb-endwithout" disabled={saving} onClick={onClose}>{t('End call without saving')}</button>
                        </div>
                    ) : (st.micInfo ? <div className="ccb-note">{micInfoText(st.micInfo)}</div> : null)}
                />
            )}
            {keysOpen && mode === 'live' && (
                <div className="ccb-dtmf">
                    {['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'].map((k) => (
                        <button type="button" key={k} onClick={() => sendDtmfPhone(k)}>{k}</button>
                    ))}
                </div>
            )}
            <CallBar
                title={t('PBX Call')} extension={st.extension} who={who}
                stateLabel={stateLabel} stateCls={talking ? 'ok' : 'warn'} timerText={timerText}
                muted={st.muted}
                onMute={mode === 'live' ? toggleMutePhone : undefined}
                onEnd={mode === 'live' && st.phase !== 'ended' ? () => hangupPhone() : close}
                onKeypad={mode === 'live' ? () => setKeysOpen(!keysOpen) : undefined}
                onAlerts={() => setModalOpen(!modalOpen)}
                onMinimize={() => setModalOpen(false)}
            />
            {mode === 'live' && st.phase === 'ended' && st.lastResult && (
                <div className="ccb-endednote"><b>{t('Call ended')}</b> {st.lastResult.outcome_label}{st.lastResult.charge > 0 ? ` · ৳${Number(st.lastResult.charge).toFixed(2)}` : ''}</div>
            )}
        </>
    );
}
