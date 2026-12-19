import { useState } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import { CheckCircle2, Clock, Headphones, Phone, PhoneCall, PhoneOutgoing } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import CallPanel from '@/Components/CallPanel';
import { EmptyState, PageHeader } from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { CopyButton, fmt, fmtInt } from './ui';

const OUTCOMES = [
    { value: 'verified', label: 'Verified', tone: 'is-ok' },
    { value: 'no_answer', label: 'No Answer', tone: 'is-warn' },
    { value: 'phone_off', label: 'Phone Off', tone: 'is-warn' },
    { value: 'wrong_number', label: 'Wrong Number', tone: 'is-bad' },
    { value: 'failed', label: 'Failed', tone: 'is-bad' },
];

function outcomeMeta(code) {
    return OUTCOMES.find((o) => o.value === code) || { value: code, label: code || '—', tone: '' };
}

export default function AutoCall({
    stats = {},
    waitingOrders = [],
    logs = [],
}) {
    const safeWaiting = Array.isArray(waitingOrders) ? waitingOrders : [];
    const safeLogs = Array.isArray(logs) ? logs : [];

    const first = safeWaiting[0] || null;
    const [activeOrder, setActiveOrder] = useState(first);
    const [callTarget, setCallTarget] = useState(null);

    const form = useForm({
        order_id: first?.id || '',
        phone: first?.phone || '',
        outcome: 'verified',
        minutes: 1,
    });

    const pickOrder = (o) => {
        setActiveOrder(o);
        form.setData((prev) => ({
            ...prev,
            order_id: o.id,
            phone: o.phone || '',
        }));
    };

    const submitLog = (e) => {
        e.preventDefault();
        if (!form.data.phone && !form.data.order_id) return;
        form.post('/orders/autocall/log', {
            preserveScroll: true,
            onSuccess: () => form.setData('minutes', 1),
        });
    };

    return (
        <AppLayout title={t('Auto Call Center')}>
            <Head title={t('Auto Call Center')} />
            <div className="ord-pg">
                <PageHeader
                    title={t('Auto Call Center')}
                    subtitle={t('Call waiting orders back-to-back and log verification outcomes instantly')}
                    action={
                        <Link href="/orders" className="sn-btn">
                            {t('Order List')}
                        </Link>
                    }
                />

                {/* 6 KPI Strip matching OrderToolsController@autocall stats */}
                <section className="ord-kpi-grid cols-6" aria-label={t('Call metrics')}>
                    <div className="ord-kpi-card">
                        <div className="ord-kpi-lbl">{t('Calls Today')}</div>
                        <div className="ord-kpi-val sn-num">{fmtInt(stats.calls_today ?? 0)}</div>
                    </div>
                    <div className="ord-kpi-card">
                        <div className="ord-kpi-lbl">{t('Verified')}</div>
                        <div className="ord-kpi-val sn-num" style={{ color: 'var(--ok)' }}>
                            {fmtInt(stats.verified ?? 0)}
                        </div>
                    </div>
                    <div className="ord-kpi-card">
                        <div className="ord-kpi-lbl">{t('Failed')}</div>
                        <div className="ord-kpi-val sn-num" style={{ color: 'var(--bad)' }}>
                            {fmtInt(stats.failed ?? 0)}
                        </div>
                    </div>
                    <div className="ord-kpi-card">
                        <div className="ord-kpi-lbl">{t('Minutes')}</div>
                        <div className="ord-kpi-val sn-num">{fmtInt(stats.minutes ?? 0)}</div>
                    </div>
                    <div className="ord-kpi-card">
                        <div className="ord-kpi-lbl">{t('Waiting')}</div>
                        <div className="ord-kpi-val sn-num" style={{ color: 'var(--warn)' }}>
                            {fmtInt(stats.waiting ?? safeWaiting.length)}
                        </div>
                    </div>
                    <div className="ord-kpi-card">
                        <div className="ord-kpi-lbl">{t('Balance')}</div>
                        <div className="ord-kpi-val sn-num" style={{ color: 'var(--sn-acc)' }}>
                            {fmt(stats.balance ?? 0)}
                        </div>
                    </div>
                </section>

                <div className="ord-work-grid">
                    {/* Waiting Orders Call Queue + Recent Call Logs */}
                    <div className="ord-work-main">
                        <section className="ord-surface">
                            <div className="ord-card-head" style={{ padding: '14px 16px 0' }}>
                                <div>
                                    <h2 className="ord-card-title">{t('Waiting Call Queue')}</h2>
                                    <p className="ord-card-sub sn-num">
                                        {fmtInt(safeWaiting.length)} {t('orders')}
                                    </p>
                                </div>
                            </div>

                            {safeWaiting.length === 0 ? (
                                <div style={{ padding: '14px 16px 20px' }}>
                                    <EmptyState
                                        icon={Headphones}
                                        title={t('Call queue is clear')}
                                        description={t('All pending orders have been called. New orders will queue here automatically.')}
                                    />
                                </div>
                            ) : (
                                <>
                                    <div className="ord-table-wrap">
                                        <table className="ord-tbl">
                                            <thead>
                                                <tr>
                                                    <th>{t('Invoice')}</th>
                                                    <th>{t('Customer')}</th>
                                                    <th>{t('Phone')}</th>
                                                    <th style={{ textAlign: 'right' }}>{t('Amount')}</th>
                                                    <th style={{ textAlign: 'right' }}>{t('Actions')}</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {safeWaiting.map((o) => {
                                                    const isSel = activeOrder?.id === o.id;
                                                    return (
                                                        <tr key={o.id} className={isSel ? 'is-sel' : ''}>
                                                            <td>
                                                                <div className="ord-inv-row">
                                                                    <Link href={`/orders/${o.id}`} className="ord-inv-link sn-mono">
                                                                        {o.invoice}
                                                                    </Link>
                                                                    <CopyButton value={o.invoice} label={t('Copy invoice')} />
                                                                </div>
                                                            </td>
                                                            <td style={{ fontWeight: 700 }}>{o.name || '—'}</td>
                                                            <td>
                                                                <div className="ord-phone-row">
                                                                    <span className="sn-mono" style={{ fontWeight: 700 }}>
                                                                        {toLocaleDigits(o.phone || '—')}
                                                                    </span>
                                                                    {o.phone && <CopyButton value={o.phone} label={t('Copy phone')} />}
                                                                </div>
                                                            </td>
                                                            <td style={{ textAlign: 'right', fontWeight: 800 }} className="sn-num">
                                                                {fmt(o.total)}
                                                            </td>
                                                            <td>
                                                                <div className="ord-acts">
                                                                    <button
                                                                        type="button"
                                                                        className="ord-act-btn is-pri"
                                                                        title={t('Call with browser phone')}
                                                                        onClick={() => {
                                                                            pickOrder(o);
                                                                            setCallTarget({ id: o.id, phone: o.phone, name: o.name, invoice: o.invoice });
                                                                        }}
                                                                    >
                                                                        <Phone size={13} aria-hidden="true" />
                                                                        <span>{t('Call')}</span>
                                                                    </button>
                                                                    <a href={`tel:${o.phone}`} className="ord-act-btn" title={t('Dial customer')}>
                                                                        <PhoneCall size={13} aria-hidden="true" />
                                                                    </a>
                                                                    <button
                                                                        type="button"
                                                                        className={`ord-act-btn ${isSel ? 'is-pri' : ''}`}
                                                                        onClick={() => pickOrder(o)}
                                                                    >
                                                                        <PhoneOutgoing size={13} aria-hidden="true" />
                                                                        <span>{isSel ? t('Selected') : t('Log Call')}</span>
                                                                    </button>
                                                                </div>
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                        </table>
                                    </div>

                                    <div className="ord-mobile-list">
                                        {safeWaiting.map((o) => {
                                            const isSel = activeOrder?.id === o.id;
                                            return (
                                                <article key={o.id} className={`ord-mcard ${isSel ? 'is-sel' : ''}`}>
                                                    <div className="ord-mcard-top">
                                                        <div>
                                                            <div className="ord-inv-row">
                                                                <Link href={`/orders/${o.id}`} className="ord-inv-link sn-mono">
                                                                    {o.invoice}
                                                                </Link>
                                                                <CopyButton value={o.invoice} label={t('Copy invoice')} />
                                                            </div>
                                                            <div style={{ fontWeight: 700, marginTop: 2 }}>{o.name}</div>
                                                        </div>
                                                        <div className="ord-amt-total sn-num">{fmt(o.total)}</div>
                                                    </div>
                                                    <div className="ord-mcard-foot">
                                                        <div className="ord-phone-row">
                                                            <span className="sn-mono">{toLocaleDigits(o.phone || '')}</span>
                                                            {o.phone && <CopyButton value={o.phone} label={t('Copy phone')} />}
                                                        </div>
                                                        <div className="ord-acts">
                                                            <button
                                                                type="button"
                                                                className="ord-act-btn is-pri"
                                                                onClick={() => {
                                                                    pickOrder(o);
                                                                    setCallTarget({ id: o.id, phone: o.phone, name: o.name, invoice: o.invoice });
                                                                }}
                                                            >
                                                                <Phone size={13} aria-hidden="true" />
                                                                <span>{t('Call')}</span>
                                                            </button>
                                                            <a href={`tel:${o.phone}`} className="ord-act-btn" aria-label={t('Dial customer')}>
                                                                <PhoneCall size={13} aria-hidden="true" />
                                                            </a>
                                                            <button
                                                                type="button"
                                                                className={`ord-act-btn ${isSel ? 'is-pri' : ''}`}
                                                                onClick={() => pickOrder(o)}
                                                            >
                                                                <span>{t('Log Call')}</span>
                                                            </button>
                                                        </div>
                                                    </div>
                                                </article>
                                            );
                                        })}
                                    </div>
                                </>
                            )}
                        </section>

                        {/* Recent Call Logs */}
                        <section className="ord-card">
                            <div className="ord-card-head">
                                <h2 className="ord-card-title">
                                    <PhoneCall size={15} aria-hidden="true" />
                                    <span>{t('Recent Call Outcomes')}</span>
                                </h2>
                                <span className="ord-sub sn-num">{fmtInt(safeLogs.length)} {t('logs')}</span>
                            </div>

                            {safeLogs.length === 0 ? (
                                <p className="ord-sub" style={{ margin: 0 }}>{t('No call logs yet today.')}</p>
                            ) : (
                                <div className="ord-timeline">
                                    {safeLogs.map((log, i) => {
                                        const om = outcomeMeta(log.outcome);
                                        return (
                                            <div key={`${log.phone}-${log.time}-${i}`} className="ord-tl-item">
                                                <span className="ord-tl-dot" aria-hidden="true" />
                                                <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 8, flexWrap: 'wrap' }}>
                                                    <div className="ord-phone-row">
                                                        <span className="sn-mono" style={{ fontWeight: 700, fontSize: 12.5 }}>
                                                            {toLocaleDigits(log.phone || '—')}
                                                        </span>
                                                        <span className={`ord-chip ${om.tone}`}>{t(om.label)}</span>
                                                    </div>
                                                    <span className="ord-tl-meta sn-num">
                                                        {log.staff ? `${log.staff} · ` : ''}
                                                        {fmtInt(log.minutes || 0)} {t('min')} · {toLocaleDigits(log.time || '')}
                                                    </span>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </section>
                    </div>

                    {/* Right Sticky Call Logger */}
                    <aside className="ord-work-side">
                        <section className="ord-card">
                            <div className="ord-card-head">
                                <h2 className="ord-card-title">
                                    <PhoneOutgoing size={15} aria-hidden="true" />
                                    <span>{t('Log a Call Outcome')}</span>
                                </h2>
                            </div>

                            <form onSubmit={submitLog} style={{ display: 'flex', flexDirection: 'column', gap: 11 }}>
                                <div className="ord-field">
                                    <label htmlFor="ac-order">{t('Order')}</label>
                                    <select
                                        id="ac-order"
                                        className="sn-select"
                                        value={form.data.order_id}
                                        onChange={(e) => {
                                            const id = e.target.value;
                                            const found = safeWaiting.find((x) => String(x.id) === String(id));
                                            setActiveOrder(found || null);
                                            form.setData((prev) => ({
                                                ...prev,
                                                order_id: id,
                                                phone: found?.phone || prev.phone,
                                            }));
                                        }}
                                    >
                                        <option value="">{t('Choose waiting order')}</option>
                                        {safeWaiting.map((o) => (
                                            <option key={o.id} value={o.id}>
                                                {o.invoice} · {o.name}
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                <div className="ord-field">
                                    <label htmlFor="ac-phone">{t('Customer Phone')}</label>
                                    <input
                                        id="ac-phone"
                                        type="text"
                                        className="sn-input sn-mono"
                                        value={form.data.phone}
                                        onChange={(e) => form.setData('phone', e.target.value)}
                                        placeholder="017XXXXXXXX"
                                        required
                                    />
                                </div>

                                <div className="ord-field">
                                    <label htmlFor="ac-outcome">{t('Call Outcome')}</label>
                                    <select
                                        id="ac-outcome"
                                        className="sn-select"
                                        value={form.data.outcome}
                                        onChange={(e) => form.setData('outcome', e.target.value)}
                                    >
                                        {OUTCOMES.map((o) => (
                                            <option key={o.value} value={o.value}>
                                                {t(o.label)}
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                <div className="ord-field">
                                    <label htmlFor="ac-minutes">
                                        <span>{t('Duration (min)')}</span>
                                        <Clock size={12} aria-hidden="true" />
                                    </label>
                                    <input
                                        id="ac-minutes"
                                        type="number"
                                        min={0}
                                        max={60}
                                        className="sn-input sn-num"
                                        value={form.data.minutes}
                                        onChange={(e) => form.setData('minutes', Number(e.target.value))}
                                    />
                                </div>

                                <button
                                    type="submit"
                                    className="sn-btn sn-btn-pri"
                                    style={{ width: '100%', justifyContent: 'center' }}
                                    disabled={form.processing || (!form.data.phone && !form.data.order_id)}
                                >
                                    <CheckCircle2 size={15} aria-hidden="true" />
                                    <span>{form.processing ? t('Saving...') : t('Save Call Outcome')}</span>
                                </button>
                            </form>
                        </section>
                    </aside>
                </div>
            </div>
            {callTarget ? (
                <CallPanel target={callTarget} onClose={() => setCallTarget(null)} />
            ) : null}
        </AppLayout>
    );
}
