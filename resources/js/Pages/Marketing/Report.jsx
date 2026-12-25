import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    BarChart3,
    Download,
    Info,
    Send,
    ShoppingBag,
    TrendingUp,
    Users,
    Wallet,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import MarketingStudioNav from '@/Components/MarketingStudioNav';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import { Verdict, fmt, fmtNum } from './parts';
import { t } from '@/lib/i18n';

const PRESETS = [['today', 'Today'], ['7d', 'Last 7 days'], ['month', 'This month'], ['custom', 'Custom dates']];

function fmtSignedMoney(val) {
    const num = Number(val ?? 0);
    return num < 0 ? `−${fmt(Math.abs(num))}` : fmt(num);
}

export default function Report({
    rows = [],
    totals = {
        sent: 0,
        orders: 0,
        pending_orders: 0,
        cancelled_returned_orders: 0,
        sales: 0,
        sms_cost: 0,
        sales_minus_sms: 0,
        has_complete_cost: true,
        profit: 0,
    },
    window_days = 7,
    preset = 'month',
    from = '',
    to = '',
}) {
    const [win, setWin] = useState(window_days);
    const [cFrom, setCFrom] = useState(from);
    const [cTo, setCTo] = useState(to);
    const [buyerModalRow, setBuyerModalRow] = useState(null);

    const go = (p, f = cFrom, tt = cTo) =>
        router.get('/marketing/report', p === 'custom' ? { preset: p, from: f, to: tt } : { preset: p }, {
            preserveScroll: true,
        });

    const saveWin = () => {
        if (Number(win) !== window_days) {
            router.post('/marketing/report/window', { days: Number(win) }, { preserveScroll: true });
        }
    };

    const maxSales = useMemo(
        () => Math.max(1, ...rows.map((r) => Math.max(0, Number(r.sales) || 0))),
        [rows],
    );

    const controlRows = useMemo(() => rows.filter((r) => r.control && r.control.enabled), [rows]);
    const showProfit = Boolean(totals.has_complete_cost) && totals.profit !== null;
    const headlineValue = showProfit ? totals.profit : totals.sales_minus_sms;

    return (
        <AppLayout title={t('SMS Report')}>
            <Head title={t('Marketing - SMS Report')} />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('SMS Report')}</h1>
                        <p className="sn-page-sub">
                            {t('See who ordered after reading an SMS, delivered sales, and profit. Every row includes a direct Send SMS button.')}
                        </p>
                    </div>
                    <div className="hrm-head-actions">
                        <a
                            href={`/marketing/report/export?preset=${encodeURIComponent(preset)}${preset === 'custom' ? `&from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}` : ''}`}
                            className="sn-btn sn-btn-secondary"
                        >
                            <Download size={14} /> {t('Export CSV')}
                        </a>
                        <ModuleSettingsShortcut href="/settings?group=api&tab=sms" label={t('SMS Settings')} />
                    </div>
                </div>

                <MarketingStudioNav active="report" />

                <div className="sn-card mkt-filter-strip">
                    <div className="hrm-tabs" style={{ marginBottom: 0 }}>
                        {PRESETS.map(([p, label]) => (
                            <button key={p} type="button" className={`hrm-tab${preset === p ? ' act' : ''}`} onClick={() => go(p)}>
                                {t(label)}
                            </button>
                        ))}
                    </div>

                    {preset === 'custom' && (
                        <div className="mkt-date-range">
                            <input className="sn-input" type="date" value={cFrom} onChange={(e) => setCFrom(e.target.value)} />
                            <input className="sn-input" type="date" value={cTo} onChange={(e) => setCTo(e.target.value)} />
                            <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={() => go('custom')}>{t('View')}</button>
                        </div>
                    )}

                    <div className="mkt-win-rule">
                        <b>{t('Order counting rule:')}</b> {t('After the SMS')}
                        <input
                            type="number"
                            className="mkt-ft-in sn-mono"
                            min="1"
                            max="90"
                            value={win}
                            onChange={(e) => setWin(e.target.value)}
                            onBlur={saveWin}
                        />
                        {t('days, count order under that SMS')}
                    </div>
                </div>

                <div className="mkt-kpi-grid">
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('Total SMS cost')}</span>
                            <span className="hrm-kpi-ic violet"><Wallet size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{fmt(totals.sms_cost)}</div>
                        <div className="hrm-kpi-sub">{t(':count SMS sent total', { count: fmtNum(totals.sent) })}</div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('Delivered sales from SMS')}</span>
                            <span className="hrm-kpi-ic blue"><ShoppingBag size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{fmt(totals.sales)}</div>
                        <div className="hrm-kpi-sub">
                            {t(':count delivered', { count: fmtNum(totals.orders) })}
                            {Number(totals.pending_orders || 0) > 0 ? ` · ${fmtNum(totals.pending_orders)} ${t('pending')}` : ''}
                            {Number(totals.cancelled_returned_orders || 0) > 0 ? ` · ${fmtNum(totals.cancelled_returned_orders)} ${t('cancel/return')}` : ''}
                        </div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{showProfit ? t('Net profit after SMS') : t('Sales minus SMS cost')}</span>
                            <span className={`hrm-kpi-ic ${Number(headlineValue) >= 0 ? 'green' : 'red'}`}>
                                <TrendingUp size={16} />
                            </span>
                        </div>
                        <div className={`hrm-kpi-val sn-mono ${Number(headlineValue) >= 0 ? 'green' : 'red'}`}>
                            {fmtSignedMoney(headlineValue)}
                        </div>
                        <div className="hrm-kpi-sub">
                            {showProfit
                                ? t('Delivered profit minus SMS cost')
                                : t('Product cost missing on one or more delivered orders - showing sales minus SMS cost')}
                        </div>
                    </div>
                </div>

                {controlRows.length > 0 && (
                    <div className="sn-card hrm-section-card">
                        <div className="hrm-card-head">
                            <div className="hrm-dept-title-wrap">
                                <span className="hrm-dept-ic"><Users size={16} /></span>
                                <div>
                                    <h4>{t('Comparison Group')}</h4>
                                    <p>{t('Compares customers who got the SMS vs customers who did not.')}</p>
                                </div>
                            </div>
                        </div>
                        <div className="mkt-roi-bars">
                            {controlRows.map((r) => (
                                <div key={`ctrl:${r.type}:${r.key}`} className="mkt-roi-row">
                                    <div className="mkt-roi-top">
                                        <span className="mkt-roi-lbl">
                                            <b>{t(r.label)}</b>
                                            <span className={`hrm-chip ${r.control.reliable ? 'green' : 'amber'}`}>
                                                {r.control.reliable
                                                    ? `${r.control.lift_pct > 0 ? '+' : ''}${r.control.lift_pct}%`
                                                    : t('Not enough customers yet for reliable lift comparison')}
                                            </span>
                                        </span>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                )}

                {rows.length > 0 && (
                    <div className="sn-card hrm-section-card">
                        <div className="hrm-card-head">
                            <div className="hrm-dept-title-wrap">
                                <span className="hrm-dept-ic"><BarChart3 size={16} /></span>
                                <div>
                                    <h4>{t('Delivered sales by SMS campaign & automation')}</h4>
                                    <p>{t('Only delivered orders count in sales.')}</p>
                                </div>
                            </div>
                        </div>
                        <div className="mkt-roi-bars">
                            {rows.map((r) => {
                                const w = Math.max(4, Math.round(((Number(r.sales) || 0) / maxSales) * 100));
                                const rowOk = r.has_complete_cost && r.profit !== null ? Number(r.profit) > 0 : Number(r.sales_minus_sms) > 0;
                                return (
                                    <div key={`bar:${r.type}:${r.key}`} className="mkt-roi-row">
                                        <div className="mkt-roi-top">
                                            <span className="mkt-roi-lbl">
                                                <b>{t(r.label)}</b>
                                                <span className="hrm-chip grey">{r.type === 'campaign' ? t('Campaign') : t('Automation')}</span>
                                            </span>
                                            <span className="sn-mono mkt-roi-val">
                                                {fmt(r.sales)} · <span className="hrm-muted">{t('Cost')} {fmt(r.sms_cost)}</span>
                                            </span>
                                        </div>
                                        <div className="mkt-roi-track">
                                            <i style={{ width: `${w}%`, background: rowOk ? 'var(--ok)' : 'var(--bad)' }} />
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                )}

                <div className="sn-card cust-list-card">
                    <div className="hrm-payroll-head">
                        <div>
                            <h4>{t('Detailed breakdown & direct actions')}</h4>
                            <p>{t('Click Buyers to see exactly who ordered after each SMS, or click Send SMS right away.')}</p>
                        </div>
                    </div>

                    <div className="cust-tbl-desktop sn-table-wrap">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>{t('SMS / Offer')}</th>
                                    <th className="num">{t('Sent')}</th>
                                    <th className="num">{t('Delivered')}</th>
                                    <th className="num">{t('Delivered sales')}</th>
                                    <th className="num">{t('Profit / Net')}</th>
                                    <th>{t('Actions')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => {
                                    const rowHasProfit = r.has_complete_cost && r.profit !== null;
                                    const rowVal = rowHasProfit ? r.profit : r.sales_minus_sms;
                                    const buyerCount = Array.isArray(r.buyers) ? r.buyers.length : 0;
                                    return (
                                        <tr key={`${r.type}:${r.key}`}>
                                            <td>
                                                {r.type === 'campaign' ? (
                                                    <Link href={`/marketing/campaigns/${r.key}`} style={{ fontWeight: 700, color: 'var(--sn-acc)', textDecoration: 'none' }}>
                                                        {t(r.label)}
                                                    </Link>
                                                ) : (
                                                    <div style={{ fontWeight: 700 }}>{t(r.label)}</div>
                                                )}
                                                <div className="hrm-person-sub">
                                                    {r.type === 'campaign' ? t('Campaign') : t('Automation')} · {t('Cost')}: {fmt(r.sms_cost)}
                                                    {r.coupon_orders > 0 ? ` · ${t('Coupon')}: ${r.coupon_orders}` : ''}
                                                </div>
                                            </td>
                                            <td className="num sn-mono">{fmtNum(r.sent)}</td>
                                            <td className="num sn-mono">
                                                <b>{fmtNum(r.orders)}</b>
                                                {(Number(r.pending_orders || 0) > 0 || Number(r.cancelled_returned_orders || 0) > 0) && (
                                                    <div className="hrm-person-sub">
                                                        {r.pending_orders > 0 ? `${r.pending_orders} ${t('pending')} ` : ''}
                                                        {r.cancelled_returned_orders > 0 ? `${r.cancelled_returned_orders} ${t('cancel/return')}` : ''}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="num sn-mono">{fmt(r.sales)}</td>
                                            <td className="num sn-mono" style={{ fontWeight: 700, color: Number(rowVal) < 0 ? 'var(--bad)' : 'var(--ok)' }}>
                                                <div>{fmtSignedMoney(rowVal)}</div>
                                                {!rowHasProfit && <div className="hrm-person-sub">{t('Sales minus SMS cost')}</div>}
                                            </td>
                                            <td>
                                                <div className="hrm-row-actions">
                                                    {buyerCount > 0 && (
                                                        <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" onClick={() => setBuyerModalRow(r)}>
                                                            {t('Buyers (:count)', { count: buyerCount })}
                                                        </button>
                                                    )}
                                                    {r.type === 'campaign' && (
                                                        <Link href={`/marketing/campaigns/${r.key}`} className="sn-btn sn-btn-sm">
                                                            {t('Details')}
                                                        </Link>
                                                    )}
                                                    <Link href={r.send_url || '/marketing/sms'} className="sn-btn sn-btn-primary sn-btn-sm">
                                                        <Send size={12} /> {t('Send SMS')}
                                                    </Link>
                                                </div>
                                            </td>
                                        </tr>
                                    );
                                })}
                                {rows.length === 0 && (
                                    <tr>
                                        <td colSpan={6} className="hrm-empty-cell">
                                            {t('No marketing SMS was sent in this period.')}{' '}
                                            <Link href="/marketing/sms" className="sn-btn sn-btn-primary sn-btn-sm" style={{ marginLeft: 8 }}>
                                                {t('Send SMS')}
                                            </Link>
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="cust-mob-list">
                        {rows.map((r) => {
                            const rowHasProfit = r.has_complete_cost && r.profit !== null;
                            const rowVal = rowHasProfit ? r.profit : r.sales_minus_sms;
                            const buyerCount = Array.isArray(r.buyers) ? r.buyers.length : 0;
                            return (
                                <div key={`m:${r.type}:${r.key}`} className="cust-mob-card">
                                    <div className="cust-mob-top">
                                        <div>
                                            <b>{t(r.label)}</b>
                                            <div className="hrm-person-sub">{fmtNum(r.sent)} {t('sent')} · {fmtNum(r.orders)} {t('delivered')}</div>
                                        </div>
                                        <b className="sn-mono" style={{ color: Number(rowVal) < 0 ? 'var(--bad)' : 'var(--ok)' }}>
                                            {fmtSignedMoney(rowVal)}
                                        </b>
                                    </div>
                                    <div className="cust-mob-foot">
                                        {buyerCount > 0 && (
                                            <button type="button" className="sn-btn sn-btn-secondary sn-btn-sm" onClick={() => setBuyerModalRow(r)}>
                                                {t('Buyers (:count)', { count: buyerCount })}
                                            </button>
                                        )}
                                        <Link href={r.send_url || '/marketing/sms'} className="sn-btn sn-btn-primary sn-btn-sm">
                                            <Send size={12} /> {t('Send SMS')}
                                        </Link>
                                    </div>
                                </div>
                            );
                        })}
                        {rows.length === 0 && (
                            <div className="cust-empty-inline">{t('No marketing SMS was sent in this period.')}</div>
                        )}
                    </div>
                </div>

                <div className="mkt-rule-footnote">
                    <Info size={15} strokeWidth={2} />
                    <span>
                        {t('Rule: matching campaign coupon gets credit first (even from another phone number). Otherwise the last marketing SMS sent within :days days gets credit. Only delivered orders count in sales.', {
                            days: fmtNum(window_days),
                        })}
                    </span>
                </div>
            </div>

            {buyerModalRow && (
                <div className="hrm-modal-overlay" role="presentation" onClick={() => setBuyerModalRow(null)}>
                    <div className="cust-modal" role="dialog" aria-modal="true" style={{ maxWidth: 600 }} onClick={(e) => e.stopPropagation()}>
                        <div className="cust-modal-head">
                            <h3>{t('Customers who ordered from this SMS')}</h3>
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setBuyerModalRow(null)}><X size={15} /></button>
                        </div>
                        <div className="cust-modal-form">
                            <p className="hrm-muted" style={{ fontSize: 13, margin: 0 }}>
                                <b>{buyerModalRow.label}</b>
                            </p>
                            <div style={{ maxHeight: 340, overflowY: 'auto', display: 'grid', gap: 8 }}>
                                {(buyerModalRow.buyers || []).map((b) => (
                                    <div key={b.order_id} className="mkt-drawer-cu" style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' }}>
                                        <div>
                                            <div style={{ fontWeight: 700 }}>{b.customer_name}</div>
                                            <div className="hrm-person-sub sn-mono">
                                                {b.phone} · {b.rule === 'coupon' ? t('Via coupon') : t('After SMS')}
                                            </div>
                                        </div>
                                        <div style={{ textAlign: 'right', display: 'flex', flexDirection: 'column', gap: 4, alignItems: 'flex-end' }}>
                                            <Link href={`/orders/${b.order_id}`} className="sn-btn sn-btn-secondary sn-btn-sm">
                                                {b.invoice_no} · {fmt(b.total)}
                                            </Link>
                                            <span className={`hrm-chip ${b.status === 'Delivered' ? 'green' : b.status === 'Returned' || b.status === 'Cancelled' ? 'red' : 'amber'}`}>
                                                {b.status}
                                            </span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
