import { useEffect, useRef, useState } from 'react';
import { t } from '@/lib/i18n';
import { calcOrderPopupTotals, formatSecondsClock } from './callCenterLogic';

const KEYS = [
    ['1', ''], ['2', 'ABC'], ['3', 'DEF'],
    ['4', 'GHI'], ['5', 'JKL'], ['6', 'MNO'],
    ['7', 'PQRS'], ['8', 'TUV'], ['9', 'WXYZ'],
    ['*', ''], ['0', '+'], ['#', ''],
];

export const V5Icons = {
    phone: (
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z" />
        </svg>
    ),
    end: (
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" style={{ transform: 'rotate(135deg)' }}>
            <path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z" />
        </svg>
    ),
    mic: (
        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z" />
            <path d="M19 10v2a7 7 0 0 1-14 0v-2" />
            <path d="M12 19v4" />
        </svg>
    ),
    micOff: (
        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <line x1="2" y1="2" x2="22" y2="22" />
            <path d="M18.89 13.23A7.12 7.12 0 0 0 19 12v-2" />
            <path d="M5 10v2a7 7 0 0 0 12 5" />
            <path d="M15 9.34V4a3 3 0 0 0-5.68-1.33" />
            <path d="M9 9v3a3 3 0 0 0 5.12 2.12" />
            <path d="M12 19v3" />
        </svg>
    ),
    keypad: (
        <svg width="17" height="17" viewBox="0 0 24 24" fill="currentColor">
            <circle cx="5" cy="5" r="1.7" /><circle cx="12" cy="5" r="1.7" /><circle cx="19" cy="5" r="1.7" />
            <circle cx="5" cy="12" r="1.7" /><circle cx="12" cy="12" r="1.7" /><circle cx="19" cy="12" r="1.7" />
            <circle cx="5" cy="19" r="1.7" /><circle cx="12" cy="19" r="1.7" /><circle cx="19" cy="19" r="1.7" />
        </svg>
    ),
    bell: (
        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9" />
            <path d="M13.73 21a2 2 0 0 1-3.46 0" />
        </svg>
    ),
    grip: (
        <svg width="14" height="20" viewBox="0 0 14 20" fill="currentColor">
            <circle cx="4" cy="4" r="1.4" /><circle cx="10" cy="4" r="1.4" />
            <circle cx="4" cy="10" r="1.4" /><circle cx="10" cy="10" r="1.4" />
            <circle cx="4" cy="16" r="1.4" /><circle cx="10" cy="16" r="1.4" />
        </svg>
    ),
    wifi: (
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round">
            <path d="M5 12.55a11 11 0 0 1 14.08 0" /><path d="M1.42 9a16 16 0 0 1 21.16 0" /><path d="M8.53 16.11a6 6 0 0 1 6.95 0" />
            <circle cx="12" cy="20" r="1" fill="currentColor" />
        </svg>
    ),
    pin: (
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
            <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z" /><circle cx="12" cy="10" r="3" />
        </svg>
    ),
    truck: (
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <rect x="1" y="5" width="13" height="12" rx="1" /><path d="M14 9h4l3 3v5h-7z" />
            <circle cx="6" cy="19" r="1.8" /><circle cx="17" cy="19" r="1.8" />
        </svg>
    ),
    headset: (
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
            <path d="M3 18v-6a9 9 0 0 1 18 0v6" />
            <path d="M21 19a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3zM3 19a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2H3z" />
        </svg>
    ),
    wa: (
        <svg width="15" height="15" viewBox="0 0 24 24" fill="currentColor">
            <path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm5.2 14.2c-.2.6-1.3 1.2-1.8 1.2-.5.1-1 .2-3.4-.7-2.9-1.2-4.7-4.1-4.9-4.3-.1-.2-1.1-1.5-1.1-2.9s.7-2 1-2.3c.2-.3.5-.3.7-.3h.5c.2 0 .4 0 .6.5l.9 2.1c.1.2.1.4 0 .6l-.4.6-.4.5c-.1.1-.3.3-.1.6.2.3.8 1.3 1.7 2.1 1.2 1.1 2.2 1.4 2.5 1.6.3.1.5.1.7-.1l1-1.2c.2-.3.4-.2.7-.1l2.1 1c.3.2.5.3.6.4 0 .1 0 .7-.2 1.1z" />
        </svg>
    ),
    clock: (
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
            <circle cx="12" cy="12" r="10" /><polyline points="12 6 12 12 16 14" />
        </svg>
    ),
    play: (
        <svg width="11" height="11" viewBox="0 0 24 24" fill="currentColor"><polygon points="6 4 20 12 6 20 6 4" /></svg>
    ),
    pause: (
        <svg width="11" height="11" viewBox="0 0 24 24" fill="currentColor"><rect x="6" y="4" width="4" height="16" /><rect x="14" y="4" width="4" height="16" /></svg>
    ),
};

const money = (v) => `৳${Number(v || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`;
const durText = (sec) => `${Math.floor(sec / 60)}m ${sec % 60}s`;

/** Reusable Prototype v5 Inline Recording Playbar (.ccb-pl). */
export function InlinePlaybar({ recId, durationSec = 18, src }) {
    const [playing, setPlaying] = useState(false);
    const [pct, setPct] = useState(0);
    const audioRef = useRef(null);
    const timerRef = useRef(null);
    const resolvedSrc = src || (recId ? `/call-center/call/${recId}/recording` : null);

    useEffect(() => () => {
        if (timerRef.current) clearInterval(timerRef.current);
        if (audioRef.current) {
            try { audioRef.current.pause(); } catch { /* ignore */ }
        }
    }, []);

    const toggle = () => {
        if (playing) {
            setPlaying(false);
            if (timerRef.current) { clearInterval(timerRef.current); timerRef.current = null; }
            if (audioRef.current) try { audioRef.current.pause(); } catch { /* ignore */ }
            return;
        }
        if (!resolvedSrc) {
            setPlaying(false);
            return;
        }
        setPlaying(true);
        if (!audioRef.current) {
            audioRef.current = new Audio(resolvedSrc);
            audioRef.current.addEventListener('timeupdate', () => {
                const a = audioRef.current;
                if (a?.duration) setPct(Math.min(100, (a.currentTime / a.duration) * 100));
            });
            audioRef.current.addEventListener('ended', () => { setPlaying(false); setPct(0); });
            audioRef.current.addEventListener('error', () => { setPlaying(false); });
        }
        audioRef.current.play().catch(() => setPlaying(false));
    };

    return (
        <span className="ccb-pl">
            <button type="button" className="ccb-pl-btn" onClick={toggle} aria-label={playing ? t('Pause') : t('Play')}>
                {playing ? V5Icons.pause : V5Icons.play}
            </button>
            <span className="ccb-pl-track"><i style={{ width: `${pct}%` }} /></span>
            <span className="ccb-pl-dur">{formatSecondsClock(durationSec)}</span>
        </span>
    );
}

/** Green round FAB (omitted completely when seller has no active package). */
export function V5Fab({ visible = true, connecting = false, blocked = false, onClick, title }) {
    if (!visible) return null;
    const cls = `phn-fab ccb-fab${blocked ? ' blocked' : connecting ? ' off' : ''}`;
    return (
        <button type="button" className={cls} title={title || t('Phone')} aria-label={title || t('Phone')} onClick={onClick}>
            {V5Icons.phone}
        </button>
    );
}

/** Exact Prototype v5 Dial Pad (Desktop floating card / Mobile full-screen phone sheet). */
export function V5DialPad({
    open,
    onClose,
    registered = true,
    extension = '',
    gateReason = null,
    minutesLeft = null,
    num,
    onNumChange,
    onDial,
    dialing = false,
    dialError = '',
    recent = [],
    onUpgradeClick,
}) {
    const [tab, setTab] = useState('keypad');
    if (!open) return null;

    const outgoingBlocked = gateReason === 'no_minutes' || gateReason === 'fee_overdue' || gateReason === 'suspended' || gateReason === 'setup_incomplete';
    const readyCls = outgoingBlocked ? 'ccb-ready blocked' : registered ? 'ccb-ready' : 'ccb-ready off';
    const readyMsg = gateReason === 'no_minutes'
        ? t('0 minutes left · Incoming calls stay free')
        : gateReason === 'fee_overdue'
            ? t('Monthly fee overdue · Incoming calls stay free')
            : gateReason === 'setup_incomplete'
                ? t('Finish Call Center setup to dial out')
                : registered
                    ? `${t('Ready to receive')}${extension ? ` · ${t('Extension')} ${extension}` : ''}`
                    : t('Phone is connecting...');

    return (
        <div className="ccb-pad" role="dialog" aria-label="PBX Phone">
            <div>
                <div className="ccb-padhead">
                    <span>PBX Phone</span>
                    {typeof minutesLeft === 'number' && gateReason === 'low_minutes' && (
                        <span className="ccb-pill" style={{ marginLeft: 8 }}>{minutesLeft}m left</span>
                    )}
                    <button type="button" className="ccb-x" onClick={onClose} aria-label={t('Close')}>×</button>
                </div>

                <div className={readyCls}>
                    <span className="ccb-dot" />
                    <span style={{ flex: 1, minWidth: 0 }}>{readyMsg}</span>
                    {(gateReason === 'no_minutes' || gateReason === 'fee_overdue') && onUpgradeClick && (
                        <button type="button" className="ccb-simpill" onClick={onUpgradeClick}>{t('Top up')}</button>
                    )}
                </div>

                <div className="ccb-tabs">
                    <button type="button" className={tab === 'keypad' ? 'on' : ''} onClick={() => setTab('keypad')}>
                        {V5Icons.keypad} {t('Keypad')}
                    </button>
                    <button type="button" className={tab === 'recent' ? 'on' : ''} onClick={() => setTab('recent')}>
                        {V5Icons.clock} {t('Recent')}
                    </button>
                </div>
            </div>

            {tab === 'keypad' ? (
                <div>
                    <input
                        id="cc-num"
                        className="ccb-num"
                        value={num}
                        onChange={(e) => onNumChange(e.target.value.replace(/[^0-9+*#]/g, ''))}
                        placeholder="01XXXXXXXXX"
                        inputMode="tel"
                        aria-label={t('Phone number')}
                    />
                    <div className="ccb-keys">
                        {KEYS.map(([k, sub]) => (
                            <button type="button" key={k} onClick={() => onNumChange((String(num || '') + k).slice(0, 15))}>
                                <b>{k}</b>
                                {sub ? <small>{sub}</small> : <small>&nbsp;</small>}
                            </button>
                        ))}
                    </div>
                    {dialError && <p className="ccb-err">{dialError}</p>}
                    <div className="ccb-padfoot">
                        <button type="button" className="ccb-clear" onClick={() => onNumChange('')}>{t('Clear')}</button>
                        <button
                            type="button"
                            className="ccb-callbtn"
                            disabled={dialing || outgoingBlocked || String(num || '').replace(/\D/g, '').length < 11}
                            onClick={() => onDial(num)}
                            aria-label={t('Call')}
                        >
                            {V5Icons.phone}
                        </button>
                        <button type="button" className="ccb-back" onClick={() => onNumChange(String(num || '').slice(0, -1))} aria-label={t('Backspace')}>
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
                                <path d="M21 5H9l-6 7 6 7h12a1 1 0 0 0 1-1V6a1 1 0 0 0-1-1z" />
                                <path d="m12 9 6 6M18 9l-6 6" />
                            </svg>
                        </button>
                    </div>
                    <p className="ccb-helper">{t('Bangladesh mobile number — type or paste, then press call.')}</p>
                </div>
            ) : (
                <div className="ccb-recent">
                    {(!recent || recent.length === 0) && <p className="ccb-helper">{t('No recent calls yet.')}</p>}
                    {(recent || []).map((r, idx) => (
                        <div className="ccb-recent-row" key={`${r.phone}-${idx}`}>
                            <button type="button" className="ccb-recent-info" onClick={() => !outgoingBlocked && onDial(r.phone)}>
                                <b>{r.name || t('Unknown')}</b>
                                <span>{r.phone} · {r.time}</span>
                            </button>
                            <button
                                type="button"
                                className="ccb-recent-call"
                                disabled={outgoingBlocked || dialing}
                                onClick={() => onDial(r.phone)}
                                title={t('Call')}
                                aria-label={`${t('Call')} ${r.phone}`}
                            >
                                {V5Icons.phone}
                            </button>
                        </div>
                    ))}
                    {dialError && <p className="ccb-err">{dialError}</p>}
                </div>
            )}
        </div>
    );
}

/** Draggable Prototype v5 Floating Call Bar with Minimize & all live call states. */
export function V5CallBar({
    title,
    extension,
    who,
    stateLabel,
    stateCls,
    timerText,
    talking = false,
    ringing = false,
    incoming = false,
    ended = false,
    muted = false,
    minimized = false,
    modalOpen = false,
    onMute,
    onEnd,
    onAnswer,
    onKeypad,
    onAlerts,
    onMinimize,
    endTitle,
    previewActions = null,
}) {
    const barRef = useRef(null);
    const dragRef = useRef(null);
    const [pos, setPos] = useState(null);

    useEffect(() => {
        if (minimized) setPos(null);
    }, [minimized]);

    const onPointerDownGrip = (e) => {
        if (!barRef.current || window.innerWidth <= 767) return;
        const rect = barRef.current.getBoundingClientRect();
        dragRef.current = { startX: e.clientX, startY: e.clientY, left: rect.left, top: rect.top, w: rect.width, h: rect.height };
        e.currentTarget.setPointerCapture?.(e.pointerId);
    };
    const onPointerMoveGrip = (e) => {
        if (!dragRef.current) return;
        const { startX, startY, left, top, w, h } = dragRef.current;
        const nextLeft = Math.max(12, Math.min(window.innerWidth - w - 12, left + (e.clientX - startX)));
        const nextTop = Math.max(12, Math.min(window.innerHeight - h - 12, top + (e.clientY - startY)));
        setPos({ left: nextLeft, top: nextTop });
    };
    const onPointerUpGrip = () => { dragRef.current = null; };

    const barCls = [
        'ccb-bar',
        talking ? 'talking' : '',
        ringing ? 'ringing' : '',
        incoming ? 'incoming' : '',
        ended ? 'ended' : '',
        stateCls === 'bad' ? 'bad' : '',
        minimized ? 'min' : '',
        pos ? 'dragged' : '',
    ].filter(Boolean).join(' ');

    const style = pos ? { left: pos.left, top: pos.top, bottom: 'auto' } : undefined;

    return (
        <div ref={barRef} className={barCls} style={style} role="region" aria-label={title}>
            <span
                className="ccb-grip ccb-hm"
                onPointerDown={onPointerDownGrip}
                onPointerMove={onPointerMoveGrip}
                onPointerUp={onPointerUpGrip}
                title={t('Drag call bar')}
            >
                {V5Icons.grip}
            </span>
            <span className="ccb-ic">{V5Icons.phone}</span>
            <span className="ccb-main">
                <span className="ccb-top">
                    <b>{title}</b>
                    {extension && <span className="ccb-ext ccb-hm">{extension}</span>}
                    <span className="ccb-who">{who}</span>
                </span>
                <span className="ccb-sub">
                    <span className={`ccb-pill ${stateCls || ''}`}>{stateLabel}</span>
                    <span className="ccb-timer">{timerText}</span>
                    <span className="ccb-wave ccb-hm" aria-hidden="true">
                        <i /><i /><i /><i /><i /><i /><i /><i /><i />
                    </span>
                    <span className="ccb-good ccb-hm">GOOD</span>
                </span>
            </span>
            <span className="ccb-actions">
                {previewActions}
                {!minimized && onMute && (
                    <button
                        type="button"
                        className={`ccb-btn ${muted ? 'on' : ''}`}
                        title={muted ? t('Unmute') : t('Mute')}
                        aria-label={muted ? t('Unmute') : t('Mute')}
                        onClick={onMute}
                    >
                        {muted ? V5Icons.micOff : V5Icons.mic}
                    </button>
                )}
                {onAnswer && (
                    <button type="button" className="ccb-btn answer" title={t('Answer')} aria-label={t('Answer')} onClick={onAnswer}>
                        {V5Icons.phone}
                    </button>
                )}
                {onEnd && (
                    <button type="button" className="ccb-btn end" title={endTitle || t('End call')} aria-label={endTitle || t('End call')} onClick={onEnd}>
                        {V5Icons.end}
                    </button>
                )}
                {!minimized && onKeypad && (
                    <button type="button" className="ccb-btn" title={t('Keypad')} aria-label={t('Keypad')} onClick={onKeypad}>
                        {V5Icons.keypad}
                    </button>
                )}
                {!minimized && onAlerts && (
                    <button type="button" className={`ccb-btn ${modalOpen ? 'active' : ''}`} title={t('Order popup')} aria-label={t('Order popup')} onClick={onAlerts}>
                        {V5Icons.bell}
                    </button>
                )}
                {onMinimize && (
                    <button
                        type="button"
                        className="ccb-btn"
                        title={minimized ? t('Expand') : t('Minimize')}
                        aria-label={minimized ? t('Expand') : t('Minimize')}
                        onClick={onMinimize}
                    >
                        {minimized ? '⤢' : '−'}
                    </button>
                )}
            </span>
        </div>
    );
}

/** Exact Prototype v5 Order Call Modal with inline order edits & post-call banner. */
export function V5OrderModal({
    open = true,
    customer,
    phone,
    extension,
    timerText,
    talking = false,
    callEnded = false,
    endedDurationSec = 0,
    onClose,
    onEnd,
    onResolve,
    resolved = false,
    onStatusChange,
    onSaveOrderEdit,
    footerExtra,
}) {
    const [status, setStatus] = useState(customer?.order?.status || 'Pending');
    const [editing, setEditing] = useState(false);
    const [draftAddress, setDraftAddress] = useState('');
    const [draftArea, setDraftArea] = useState('Inside Dhaka');
    const [draftItems, setDraftItems] = useState([]);

    useEffect(() => {
        setStatus(customer?.order?.status || 'Pending');
        setDraftAddress(customer?.address || '');
        setDraftArea(customer?.order?.delivery_area || 'Inside Dhaka');
        setDraftItems((customer?.order?.items || []).map((it) => ({ ...it })));
        setEditing(false);
    }, [customer?.order?.id, customer?.order?.status, customer?.address]);

    if (!open || !customer) return null;

    const o = customer.order;
    const activeItems = editing ? draftItems : (o?.items || []);
    const totals = o
        ? calcOrderPopupTotals(activeItems, editing ? draftArea : o.delivery_area, editing ? null : o.delivery_charge)
        : { subtotal: 0, deliveryCharge: 0, total: 0 };

    const applyStatus = (s) => {
        if (!o) return;
        setStatus(s);
        onStatusChange?.(o.id, s);
    };

    const saveEdits = () => {
        onSaveOrderEdit?.({
            orderId: o?.id,
            phone,
            address: draftAddress,
            delivery_area: draftArea,
            delivery_charge: totals.deliveryCharge,
            items: draftItems,
        });
        setEditing(false);
    };

    const statusTone = status === 'Processing' || status === 'Delivered'
        ? 'ok'
        : status === 'Cancelled' || status === 'Returned'
            ? 'bad'
            : '';

    const initials = (customer.name || t('Unknown caller'))
        .trim()
        .split(/\s+/)
        .slice(0, 2)
        .map((w) => w.charAt(0).toUpperCase())
        .join('') || 'C';

    const waNumber = String(phone || '').replace(/\D/g, '').replace(/^0/, '880');

    return (
        <div className="ccb-overlay" onClick={(e) => { if (e.target === e.currentTarget) onClose?.(); }}>
            <div className="ccb-modal" role="dialog" aria-modal="true" aria-label={o ? `${t('Web Order')} #${o.invoice}` : customer.name || phone}>
                <div className="ccb-mtop">
                    <div className="ccb-mhead">
                        <div className="ccb-mhead-title">
                            <b>{o ? `${t('Web Order')} #${o.invoice}` : (customer.name || phone)}</b>
                            {o && <span className={`ccb-statuspill ${statusTone}`}>{t(status)}</span>}
                        </div>
                        <div className="ccb-mhead-right">
                            <span className={`ccb-callchip ${callEnded ? 'ended' : talking ? 'live' : 'warn'}`}>
                                <span className="ccb-callchip-dot" />
                                <span>
                                    {callEnded
                                        ? `${t('Ended')} · ${durText(endedDurationSec || 0)}`
                                        : `${talking ? t('Talking') : t('Calling…')} · ${timerText}`}
                                </span>
                                {extension && <span className="ccb-callchip-ext">{extension}</span>}
                            </span>
                            <button type="button" className="ccb-x" onClick={onClose} aria-label={t('Close')}>×</button>
                        </div>
                    </div>
                    {o && (
                        <div className="ccb-msub">
                            <span className="ccb-src">{o.source || t('Website')}</span>
                            <span>{o.date}</span>
                        </div>
                    )}
                </div>

                <div className="ccb-mbody">
                    {customer.missed_count > 0 && !resolved && (
                        <div className="ccb-alert">
                            <div className="ccb-alert-copy">
                                <b>{customer.missed_count} {t('missed calls from this customer')}</b>
                                <span>{t('Unresolved')}</span>
                            </div>
                            <button type="button" onClick={onResolve}>{t('Resolve')}</button>
                        </div>
                    )}

                    {callEnded && (
                        <div className="ccb-after">
                            <span>{t('Call ended')} · {durText(endedDurationSec || 0)}. {t('Confirm, edit or cancel this order.')}</span>
                        </div>
                    )}

                    <div className="ccb-card ccb-custcard">
                        <div className="ccb-cust-top">
                            <span className="ccb-cav" aria-hidden="true">{initials}</span>
                            <div className="ccb-cust-meta">
                                <b className="ccb-cname">{customer.name || t('Unknown caller')}</b>
                                <div className="ccb-cphone">{phone}</div>
                            </div>
                            <div className="ccb-cust-acts">
                                <a className="ccb-cicon blue" href={`tel:${phone}`} title={t('Call')} aria-label={t('Call')}>
                                    {V5Icons.phone}
                                </a>
                                <a
                                    className="ccb-cicon green"
                                    href={`https://wa.me/${waNumber}`}
                                    target="_blank"
                                    rel="noreferrer"
                                    title="WhatsApp"
                                    aria-label="WhatsApp"
                                >
                                    {V5Icons.wa}
                                </a>
                                {!callEnded && onEnd && (
                                    <button type="button" className="ccb-cicon red" onClick={onEnd} title={t('End call')} aria-label={t('End call')}>
                                        {V5Icons.end}
                                    </button>
                                )}
                            </div>
                        </div>

                        {editing ? (
                            <div style={{ marginTop: 9 }}>
                                <input
                                    className="ccb-einp"
                                    value={draftAddress}
                                    onChange={(e) => setDraftAddress(e.target.value)}
                                    placeholder={t('Delivery address')}
                                />
                            </div>
                        ) : (
                            customer.address && <div className="ccb-addr">{V5Icons.pin} <span>{customer.address}</span></div>
                        )}

                        {customer.stats && (
                            <div className="ccb-statsbar">
                                {customer.stats.success_rate !== null && customer.stats.success_rate !== undefined && (
                                    <span className={`ccb-ratechip ${customer.stats.success_rate < 75 ? 'warn' : ''}`}>
                                        {t('Success rate')} {customer.stats.success_rate}%
                                    </span>
                                )}
                                <span className="ccb-statstxt">
                                    {customer.stats.orders} {t('orders')} · {customer.stats.delivered} {t('delivered')}
                                    {customer.stats.cancelled > 0 ? ` · ${customer.stats.cancelled} ${t('cancelled')}` : ''}
                                </span>
                            </div>
                        )}
                    </div>

                    {o && (
                        <div className="ccb-card ccb-ordercard">
                            <div className="ccb-orderhead">
                                <span className="ccb-label" style={{ marginBottom: 0 }}>{t('ORDER ITEMS')}</span>
                                <span className="ccb-countpill">
                                    {activeItems.length} {activeItems.length === 1 ? t('item') : t('items')}
                                </span>
                            </div>

                            <div className="ccb-itemslist">
                                {activeItems.map((it, i) => (
                                    <div className="ccb-item" key={it.id || i}>
                                        <span className="ccb-thumb">{(it.name || '?').trim().charAt(0).toUpperCase()}</span>
                                        <span className="ccb-imain">
                                            <b>{it.name}</b>
                                            <small>{it.sku ? `${it.sku} · ` : ''}{money(it.price)}</small>
                                        </span>
                                        {editing ? (
                                            <input
                                                type="number"
                                                min={1}
                                                className="ccb-eqty"
                                                value={it.qty}
                                                onChange={(e) => {
                                                    const qty = Math.max(1, Number(e.target.value) || 1);
                                                    setDraftItems((prev) => prev.map((row, idx) => (idx === i ? { ...row, qty } : row)));
                                                }}
                                            />
                                        ) : (
                                            <small className="ccb-ext">× {it.qty}</small>
                                        )}
                                        <b className="ccb-iprice">{money(it.price * it.qty)}</b>
                                    </div>
                                ))}
                            </div>

                            <div className="ccb-odiv" />

                            <div className="ccb-drow">
                                <span>{t('Subtotal')}</span>
                                <b>{money(totals.subtotal)}</b>
                            </div>
                            <div className="ccb-drow">
                                <span>{t('Delivery area')}</span>
                                {editing ? (
                                    <select
                                        className="ccb-statussel"
                                        style={{ width: 'auto' }}
                                        value={draftArea}
                                        onChange={(e) => setDraftArea(e.target.value)}
                                    >
                                        <option value="Inside Dhaka">{t('Inside Dhaka')} (৳60)</option>
                                        <option value="Outside Dhaka">{t('Outside Dhaka')} (৳120)</option>
                                    </select>
                                ) : (
                                    <b>{V5Icons.truck} {o.delivery_area || '—'}</b>
                                )}
                            </div>
                            <div className="ccb-drow">
                                <span>{t('Delivery charge')}</span>
                                <b>{money(totals.deliveryCharge)}</b>
                            </div>

                            <div className="ccb-codband">
                                <span>{t('Total · COD')}</span>
                                <b>{money(totals.total)}</b>
                            </div>
                        </div>
                    )}

                    {(customer.call_history || []).length > 0 && (
                        <div className="ccb-card" style={{ marginBottom: 4 }}>
                            <div className="ccb-histhead">
                                {V5Icons.headset} {t('PBX Call History')} <span className="ccb-count">{customer.call_history.length}</span>
                            </div>
                            {customer.call_history.map((h) => (
                                <div className={`ccb-hist ${h.outcome === 'verified' ? 'ok' : 'bad'}`} key={h.id}>
                                    <div className="ccb-hrow">
                                        <span className={`ccb-hpill ${h.outcome === 'verified' ? 'ok' : 'bad'}`}>
                                            {h.outcome === 'verified' ? '✓ ' : '◷ '}{h.outcome_label}
                                        </span>
                                        {(h.extension || extension) && <span className="ccb-ext">{h.extension || extension}</span>}
                                        <b>{h.staff || ''}</b>
                                        <span className="ccb-htime">{h.time}</span>
                                    </div>
                                    <div className="ccb-hdur">
                                        <span>{t('Call time')} {durText(h.duration_sec)}</span>
                                        {h.has_recording && <InlinePlaybar recId={h.id} durationSec={h.duration_sec} />}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}

                    {footerExtra}
                </div>

                {o && (
                    <div className="ccb-mfoot">
                        {editing ? (
                            <div className="ccb-foot">
                                <button type="button" className="ccb-confirm" onClick={saveEdits}>✓ {t('Save changes')}</button>
                                <button type="button" className="ccb-change" onClick={() => setEditing(false)}>{t('Discard')}</button>
                            </div>
                        ) : (
                            <>
                                <div className="ccb-foot">
                                    <button type="button" className="ccb-confirm" onClick={() => applyStatus('Processing')}>✓ {t('Confirm order')}</button>
                                    <button type="button" className="ccb-change" onClick={() => setEditing(true)}>✎ {t('Edit')}</button>
                                    <button type="button" className="ccb-cancel" onClick={() => applyStatus('Cancelled')}>× {t('Cancel')}</button>
                                </div>
                                <div className="ccb-foot-util">
                                    <select className="ccb-statussel" value={status} onChange={(e) => applyStatus(e.target.value)} aria-label={t('Order status')}>
                                        {status === 'Pending' && <option value="Pending">{t('Pending')}</option>}
                                        {['Processing', 'Shipped', 'Delivered', 'Returned', 'Cancelled'].map((s) => (
                                            <option key={s} value={s}>{t(s)}</option>
                                        ))}
                                    </select>
                                    <a className="ccb-fulllink" href={`/orders/${o.id}`}>{t('Open full order')} →</a>
                                </div>
                            </>
                        )}
                    </div>
                )}
            </div>
        </div>
    );
}

