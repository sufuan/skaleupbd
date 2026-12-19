import { t } from '@/lib/i18n';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import {
    clearPhoneCall,
    dialWithApp,
    getPhoneState,
    hangupPhone,
    micInfoText,
    sendDtmfPhone,
    subscribePhone,
    toggleMutePhone,
} from '@/lib/phone';
import { V5CallBar, V5OrderModal } from '@/Components/CallCenter/V5Phone';

const OUTCOMES = [
    { key: 'verified', label: 'Talked', cls: 'ok' },
    { key: 'no_answer', label: 'No answer', cls: '' },
    { key: 'phone_off', label: 'Phone off', cls: '' },
    { key: 'wrong_number', label: 'Wrong number', cls: '' },
    { key: 'failed', label: 'Failed', cls: 'bad' },
];

export function fmtClock(ms) {
    const s = Math.max(0, Math.floor(ms / 1000));
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

export const CallBar = V5CallBar;
export const OrderCallModal = V5OrderModal;

export default function CallPanel({ target, orderId, phone, customerName, onClose }) {
    const resolvedTarget = target || { id: orderId ?? null, phone: phone || '', name: customerName || '' };

    const [mode, setMode] = useState('starting');
    const [liveError, setLiveError] = useState('');
    const [st, setSt] = useState(() => getPhoneState());
    const [keysOpen, setKeysOpen] = useState(false);
    const [modalOpen, setModalOpen] = useState(false);
    const [minimized, setMinimized] = useState(false);
    const [seconds, setSeconds] = useState(0);
    const [saving, setSaving] = useState(false);
    const [customer, setCustomer] = useState(null);
    const [resolved, setResolved] = useState(false);
    const started = useRef(Date.now());

    useEffect(() => {
        const q = new URLSearchParams({ phone: resolvedTarget.phone || '' });
        if (resolvedTarget.id) q.set('order_id', resolvedTarget.id);
        fetch(`/call-center/incoming?${q}`, { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : null))
            .then((data) => { if (data) setCustomer(data); })
            .catch(() => {});
    }, [resolvedTarget.phone, resolvedTarget.id]);

    useEffect(() => {
        let alive = true;
        dialWithApp({ phone: resolvedTarget.phone, orderId: resolvedTarget.id || null, name: resolvedTarget.name || '' })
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

    // Auto-open Order Call Popup on talk/connect (v5)
    useEffect(() => {
        if (talking || mode === 'manual') {
            setModalOpen(true);
        }
    }, [talking, mode]);

    const close = () => {
        if (mode === 'live' && ['dialing', 'ringing', 'in_call'].includes(st.phase)) hangupPhone();
        if (mode === 'live') clearPhoneCall();
        onClose();
    };

    const saveManual = (outcome) => {
        setSaving(true);
        router.post('/call-center/log', {
            order_id: resolvedTarget.id || null,
            phone: resolvedTarget.phone,
            outcome,
            minutes: Math.max(0, Math.round(seconds / 60)),
        }, { preserveScroll: true, onFinish: () => { setSaving(false); onClose(); } });
    };

    const resolveMissed = () => {
        setResolved(true);
        router.post('/call-center/log', { order_id: resolvedTarget.id || null, phone: resolvedTarget.phone, outcome: 'verified', minutes: 0 }, { preserveScroll: true });
    };

    const handleStatusChange = (oId, nextStatus) => {
        router.post('/orders/bulk-status', { ids: [oId], status: nextStatus }, { preserveScroll: true });
    };

    const handleSaveOrderEdit = ({ orderId: oId, address, delivery_area, delivery_charge, items }) => {
        if (oId) {
            router.post(`/orders/${oId}`, { address, delivery_area, delivery_charge, items }, { preserveScroll: true });
        }
    };

    const ended = mode === 'live' && st.phase === 'ended';
    const endedOutcome = st.lastResult?.outcome;
    const endedSec = st.lastResult?.duration_sec || (st.answeredAt ? Math.max(0, Math.floor((Date.now() - st.answeredAt) / 1000)) : 0);

    // Timer counts ONLY after answer; stays 0:00 while dialing/ringing.
    const timerText = talking ? fmtClock(Date.now() - st.answeredAt) : ended && endedSec > 0 ? fmtClock(endedSec * 1000) : '0:00';
    const stateLabel = mode === 'starting' ? t('Calling…')
        : mode === 'manual' ? t('Ringing')
            : ended ? (endedOutcome === 'busy' ? t('Busy') : endedOutcome === 'no_answer' ? t('No answer') : t('Call ended'))
                : talking ? t('Talking') : st.phase === 'ringing' ? t('Ringing') : t('Calling…');
    const stateCls = talking ? 'ok' : ended ? (endedOutcome === 'verified' ? 'ok' : 'bad') : 'warn';
    const who = `${resolvedTarget.name || customer?.name || ''}${(resolvedTarget.name || customer?.name) ? ' · ' : ''}${resolvedTarget.phone}`;

    return (
        <>
            {modalOpen && customer && (
                <V5OrderModal
                    open={modalOpen}
                    customer={customer}
                    phone={resolvedTarget.phone}
                    extension={st.extension}
                    timerText={timerText}
                    talking={talking}
                    callEnded={ended}
                    endedDurationSec={endedSec}
                    onClose={() => { setModalOpen(false); if (ended) close(); }}
                    onEnd={mode === 'live' && !ended ? hangupPhone : undefined}
                    onResolve={resolveMissed}
                    resolved={resolved}
                    onStatusChange={handleStatusChange}
                    onSaveOrderEdit={handleSaveOrderEdit}
                    footerExtra={mode === 'manual' ? (
                        <div className="ccb-manual">
                            {liveError && <div className="ccb-note">{liveError} {t('You can still log the call below.')}</div>}
                            <a className="ccb-dial" href={`tel:${resolvedTarget.phone}`}>{t('Open phone dialer')}</a>
                            <div className="ccb-outcomes">
                                {OUTCOMES.map((o) => (
                                    <button type="button" key={o.key} className={`ccb-out ${o.cls}`} disabled={saving} onClick={() => saveManual(o.key)}>
                                        {t(o.label)}
                                    </button>
                                ))}
                            </div>
                            <button type="button" className="ccb-endwithout" disabled={saving} onClick={onClose}>
                                {t('End call without saving')}
                            </button>
                        </div>
                    ) : (st.micInfo ? <div className="ccb-note">{micInfoText(st.micInfo)}</div> : null)}
                />
            )}

            {keysOpen && mode === 'live' && !ended && (
                <div className="ccb-dtmf">
                    {['1', '2', '3', '4', '5', '6', '7', '8', '9', '*', '0', '#'].map((k) => (
                        <button type="button" key={k} onClick={() => sendDtmfPhone(k)}>{k}</button>
                    ))}
                </div>
            )}

            <V5CallBar
                title={t('PBX Call')}
                extension={st.extension}
                who={who}
                stateLabel={stateLabel}
                stateCls={stateCls}
                timerText={timerText}
                talking={talking}
                ringing={st.phase === 'ringing' || st.phase === 'dialing'}
                ended={ended}
                muted={st.muted}
                minimized={minimized}
                modalOpen={modalOpen}
                onMute={mode === 'live' && !ended ? toggleMutePhone : undefined}
                onEnd={mode === 'live' && !ended ? hangupPhone : close}
                onKeypad={mode === 'live' && !ended ? () => setKeysOpen((v) => !v) : undefined}
                onAlerts={() => setModalOpen((v) => !v)}
                onMinimize={() => setMinimized((v) => !v)}
                endTitle={ended ? t('Close') : t('End call')}
            />
        </>
    );
}
