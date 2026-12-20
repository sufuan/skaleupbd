import { t } from '@/lib/i18n';
import { useCallback, useEffect, useRef, useState } from 'react';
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
import { V5CallBar, V5DialPad, V5Fab, V5OrderModal } from '@/Components/CallCenter/V5Phone';
import { fmtClock } from '@/Components/CallPanel';
import { router } from '@inertiajs/react';

/**
 * Global PBX browser phone host (rendered on non-/call-center pages via AppLayout).
 * Strictly honors CallCenter Prototype v5:
 * - No active package => FAB is NOT rendered.
 * - Timer counts ONLY after call is answered.
 */
export default function PhoneHost() {
    // Owner rule 2026-12-20: the platform admin keeps his dial pad
    // on platform/admin pages too, so /admin is no longer excluded.
    // AppLayout still keeps this host off /call-center, where the
    // Call Center shell renders its own phone (no duplicates). The
    // FAB itself still needs a real SIP config (st.ready) - with no
    // PBX bridge configured nothing fake is shown.
    return <PhoneHostInner />;
}

function PhoneHostInner() {
    const [st, setSt] = useState(() => getPhoneState());
    const [padOpen, setPadOpenState] = useState(() => sessionStorage.getItem('ccb-pad') === '1');
    const setPadOpen = (v) => { setPadOpenState(v); sessionStorage.setItem('ccb-pad', v ? '1' : '0'); };
    const [num, setNumState] = useState(() => sessionStorage.getItem('ccb-num') || '');
    const setNum = (v) => setNumState((prev) => {
        const n = typeof v === 'function' ? v(prev) : v;
        sessionStorage.setItem('ccb-num', n);
        return n;
    });

    const [dialing, setDialing] = useState(false);
    const [recent, setRecent] = useState([]);
    const [hostCall, setHostCall] = useState(false);
    const [dialErr, setDialErr] = useState('');
    const [keysOpen, setKeysOpen] = useState(false);
    const [modalOpen, setModalOpen] = useState(false);
    const [minimized, setMinimized] = useState(false);
    const [customer, setCustomer] = useState(null);
    const [resolved, setResolved] = useState(false);
    const audioRef = useRef(null);

    useEffect(() => subscribePhone(setSt), []);
    useEffect(() => { ensurePhone(); }, []);

    const setAudioRef = useCallback((el) => {
        audioRef.current = el;
        setPhoneAudio(el);
    }, []);

    const talking = st.phase === 'in_call' && !!st.answeredAt;
    const [, setTick] = useState(0);
    useEffect(() => {
        if (!talking) return undefined;
        const id = setInterval(() => setTick((x) => x + 1), 500);
        return () => clearInterval(id);
    }, [talking]);

    // Sync recent calls from backend
    useEffect(() => {
        if (!padOpen) return;
        fetch('/call-center/recent', { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : { rows: [] }))
            .then((b) => setRecent(b.rows || []))
            .catch(() => {});
    }, [padOpen]);

    // Load caller details for active/incoming call
    const callPhone = st.phone || st.pendingIncoming?.phone || '';
    useEffect(() => {
        if (!callPhone || !hostCall) return;
        fetch(`/call-center/incoming?phone=${encodeURIComponent(callPhone)}`, { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : null))
            .then((data) => { if (data) setCustomer(data); })
            .catch(() => {});
    }, [hostCall, callPhone, st.phase]);

    useEffect(() => {
        if (talking && hostCall) setModalOpen(true);
    }, [talking, hostCall]);

    const pending = !['dialing', 'ringing', 'in_call'].includes(st.phase) ? st.pendingIncoming : null;
    const pendingBar = pending && (
        <V5CallBar
            title={t('Incoming PBX Call')}
            extension={st.extension}
            who={`${pending.name ? `${pending.name} · ` : ''}${pending.phone || ''}`}
            stateLabel={st.answerQueued ? t('Connecting…') : t('Incoming')}
            stateCls="info"
            timerText="0:00"
            incoming
            minimized={minimized}
            modalOpen={modalOpen}
            onAnswer={st.answerQueued ? undefined : () => {
                setHostCall(true);
                setResolved(false);
                answerIncoming();
            }}
            onEnd={hangupPhone}
            onAlerts={() => setModalOpen((v) => !v)}
            onMinimize={() => setMinimized((v) => !v)}
            endTitle={t('Decline')}
        />
    );

    const hasPackage = Boolean(st.ready);
    if (!hasPackage && !pendingBar) {
        return <audio ref={setAudioRef} autoPlay style={{ display: 'none' }} />;
    }

    const inCall = ['dialing', 'ringing', 'in_call'].includes(st.phase);
    const incoming = st.direction === 'in' && st.phase === 'ringing';
    const ended = st.phase === 'ended';
    const endedSec = st.lastResult?.duration_sec || 0;
    const timerText = talking ? fmtClock(Date.now() - st.answeredAt) : ended && endedSec > 0 ? fmtClock(endedSec * 1000) : '0:00';
    const who = `${st.name || customer?.name || st.incomingInfo?.name || ''}${(st.name || customer?.name || st.incomingInfo?.name) ? ' · ' : ''}${st.phone}`;

    const dial = async (phone) => {
        if (dialing) return;
        setDialing(true);
        setDialErr(st.registered ? '' : t('Phone is connecting...'));
        const r = await dialWithApp({ phone: String(phone).trim() });
        setDialing(false);
        if (!r.ok) {
            setDialErr(r.message);
            return;
        }
        setHostCall(true);
        setMinimized(false);
        setPadOpen(false);
        setResolved(false);
    };

    const doCloseEnded = () => {
        setHostCall(false);
        setModalOpen(false);
        setKeysOpen(false);
        clearPhoneCall();
    };

    return (
        <>
            <audio ref={setAudioRef} autoPlay style={{ display: 'none' }} />

            {hasPackage && !inCall && !ended && (
                <>
                    <V5Fab
                        visible={hasPackage}
                        connecting={!st.registered}
                        blocked={false}
                        onClick={() => setPadOpen(!padOpen)}
                        title={st.registered ? t('Phone') : t('Phone status')}
                    />
                    <V5DialPad
                        open={padOpen}
                        onClose={() => setPadOpen(false)}
                        registered={st.registered}
                        extension={st.extension}
                        gateReason={null}
                        minutesLeft={st.config?.minutesLeft}
                        num={num}
                        onNumChange={setNum}
                        onDial={dial}
                        dialing={dialing}
                        dialError={dialErr}
                        recent={recent}
                        onUpgradeClick={() => router.visit('/call-center/setup')}
                    />
                </>
            )}

            {pendingBar}

            {incoming && (
                <V5CallBar
                    title={t('Incoming PBX Call')}
                    extension={st.extension}
                    who={who}
                    stateLabel={t('Incoming')}
                    stateCls="info"
                    timerText="0:00"
                    incoming
                    ringing
                    minimized={minimized}
                    modalOpen={modalOpen}
                    onAnswer={() => {
                        setHostCall(true);
                        setResolved(false);
                        answerIncoming();
                    }}
                    onEnd={hangupPhone}
                    onAlerts={() => setModalOpen((v) => !v)}
                    onMinimize={() => setMinimized((v) => !v)}
                    endTitle={t('Decline')}
                />
            )}

            {(inCall || ended) && hostCall && !incoming && (
                <>
                    {modalOpen && customer && (
                        <V5OrderModal
                            open={modalOpen}
                            customer={customer}
                            phone={st.phone}
                            extension={st.extension}
                            timerText={timerText}
                            talking={talking}
                            callEnded={ended}
                            endedDurationSec={endedSec}
                            onClose={() => { setModalOpen(false); if (ended) doCloseEnded(); }}
                            onEnd={!ended ? hangupPhone : undefined}
                            resolved={resolved}
                            onResolve={() => {
                                setResolved(true);
                                router.post('/call-center/log', { order_id: customer.order?.id || null, phone: st.phone, outcome: 'verified', minutes: 0 }, { preserveScroll: true });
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
                    {keysOpen && !ended && (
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
                        stateLabel={ended
                            ? (st.lastResult?.outcome === 'busy' ? t('Busy') : st.lastResult?.outcome === 'no_answer' ? t('No answer') : t('Call ended'))
                            : talking ? t('Talking') : st.phase === 'ringing' ? t('Ringing') : t('Calling…')}
                        stateCls={talking ? 'ok' : ended ? (st.lastResult?.outcome === 'verified' ? 'ok' : 'bad') : 'warn'}
                        timerText={timerText}
                        talking={talking}
                        ringing={st.phase === 'ringing' || st.phase === 'dialing'}
                        ended={ended}
                        muted={st.muted}
                        minimized={minimized}
                        modalOpen={modalOpen}
                        onMute={!ended ? toggleMutePhone : undefined}
                        onEnd={!ended ? hangupPhone : doCloseEnded}
                        onKeypad={!ended ? () => setKeysOpen((v) => !v) : undefined}
                        onAlerts={() => setModalOpen((v) => !v)}
                        onMinimize={() => setMinimized((v) => !v)}
                        endTitle={ended ? t('Close') : t('End call')}
                    />
                </>
            )}
        </>
    );
}
