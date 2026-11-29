import { t } from '@/lib/i18n';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

/**
 * The PBX call panel (Call Center prototype v5): opens when staff press
 * Call / Call back on an order, runs a live timer while they talk, and
 * saves the chosen outcome as a CallLog row - which is what moves the
 * order's PBX Calls cell, the Missed Calls page and the reports.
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

export default function CallPanel({ target, onClose }) {
    const [seconds, setSeconds] = useState(0);
    const [saving, setSaving] = useState(false);
    const started = useRef(Date.now());

    useEffect(() => {
        const id = setInterval(() => setSeconds(Math.floor((Date.now() - started.current) / 1000)), 500);
        return () => clearInterval(id);
    }, []);

    const mm = String(Math.floor(seconds / 60)).padStart(2, '0');
    const ss = String(seconds % 60).padStart(2, '0');

    const save = (outcome) => {
        setSaving(true);
        router.post('/call-center/log', {
            order_id: target.id || null,
            phone: target.phone,
            outcome,
            minutes: Math.max(0, Math.round(seconds / 60)),
        }, { preserveScroll: true, onFinish: () => { setSaving(false); onClose(); } });
    };

    return (
        <div className="ccp-overlay" onClick={onClose}>
            <div className="ccp-panel" onClick={(e) => e.stopPropagation()}>
                <div className="ccp-head">
                    <span className="ccp-avatar">{phoneSvg}</span>
                    <span style={{ minWidth: 0 }}>
                        <b style={{ display: 'block', fontSize: 15, whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>{target.name || target.phone}</b>
                        <span style={{ fontSize: 12.5, color: '#64748B' }}>{target.phone}{target.invoice ? ` · ${target.invoice}` : ''}</span>
                    </span>
                    <span className="ccp-live"><span className="ccp-dot" />{t('On call')}</span>
                </div>
                <div className="ccp-timer">{mm}:{ss}</div>
                <div className="ccp-sub">{t('Calling via PBX')} · <span style={{ color: '#16A34A', fontWeight: 600 }}>{t('Signal GOOD')}</span></div>
                <a className="ccp-dial" href={`tel:${target.phone}`}>{t('Open phone dialer')}</a>
                <div className="ccp-outcomes">
                    {OUTCOMES.map((o) => (
                        <button key={o.key} className={`ccp-out ${o.cls}`} disabled={saving} onClick={() => save(o.key)}>{t(o.label)}</button>
                    ))}
                </div>
                <button className="ccp-end" disabled={saving} onClick={onClose}>{t('End call without saving')}</button>
            </div>
        </div>
    );
}
