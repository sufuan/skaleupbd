import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { BarChart3, Download, Info, ShoppingBag, TrendingUp, Users, Wallet } from 'lucide-react';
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
                            {t('Delivered orders attributed by coupon priority or last-touch SMS. Pending, cancelled and returned orders are kept separate so sales are never inflated.')}
                        </p>
                    </div>
                    <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                        <a
                            href={`/marketing/report/export?preset=${encodeURIComponent(preset)}${preset === 'custom' ? `&from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}` : ''}`}
                            className="sn-btn sn-btn-ghost"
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
                            <button
                                key={p}
                                type="button"
                                className={`hrm-tab${preset === p ? ' act' : ''}`}
                                onClick={() => go(p)}
                            >
                                {t(label)}
                            </button>
                        ))}
                    </div>

                    {preset === 'custom' && (
                        <div className="mkt-date-range">
                            <input
                                className="sn-input"
                                type="date"
                                value={cFrom}
                                onChange={(e) => setCFrom(e.target.value)}
                            />
                            <input
                                className="sn-input"
                                type="date"
                                value={cTo}
                                onChange={(e) => setCTo(e.target.value)}
                            />
                            <button type="button" className="sn-btn sn-btn-primary sn-btn-sm" onClick={() => go('custom')}>
                                {t('View')}
                            </button>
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
                        {t('days, an order is counted in the name of that SMS')}
                    </div>
                </div>

                <div className="mkt-kpi-grid">
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('Total SMS cost in this period')}</span>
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
                            <span className="hrm-kpi-lbl">
                                {showProfit ? t('Net profit after SMS') : 'SMS খরচ বাদে বিক্রি'}
                            </span>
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
                                    <h4>{t('Control Group Lift')}</h4>
                                    <p>{t('Compares Delivered conversion rate of sent customers vs held-back control customers.')}</p>
                                </div>
                            </div>
                        </div>
                        <div className="mkt-roi-bars">
                            {controlRows.map((r) => (
                                <div key={`ctrl:${r.type}:${r.key}`} className="mkt-roi-row">
                                    <div className="mkt-roi-top">
                                        <span className="mkt-roi-lbl">
                                            <b>{r.label}</b>
                                            <span className={`hrm-chip ${r.control.reliable ? 'green' : 'amber'}`}>
                                                {r.control.reliable
                                                    ? `${t('Lift')}: ${r.control.lift_pct > 0 ? '+' : ''}${r.control.lift_pct}%`
                                                    : 'ফল ভরসাযোগ্য হওয়ার মতো যথেষ্ট customer নেই'}
                                            </span>
                                        </span>
                                        <span className="sn-mono mkt-roi-val">
                                            {t('Sent')}: {r.control.sent_orders}/{r.control.sent_count} ({r.control.sent_rate}%) ·{' '}
                                            {t('Control')}: {r.control.control_orders}/{r.control.control_count} ({r.control.control_rate}%)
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
                                    <p>{t('Direct comparison of attributed delivered sales against SMS cost.')}</p>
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
                                                <b>{r.label}</b>
                                                <span className="hrm-chip grey">{r.type === 'campaign' ? t('Campaign') : t('Automation')}</span>
                                            </span>
                                            <span className="sn-mono mkt-roi-val">
                                                {fmt(r.sales)} · <span className="hrm-muted">{t('Cost')} {fmt(r.sms_cost)}</span>
                                            </span>
                                        </div>
                                        <div className="mkt-roi-track">
                                            <i
                                                style={{
                                                    width: `${w}%`,
                                                    background: rowOk ? 'var(--ok)' : 'var(--bad)',
                                                }}
                                            />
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
                            <h4>{t('Detailed breakdown')}</h4>
                            <p>{t('Campaigns and automation rules measured over the same attribution window.')}</p>
                        </div>
                    </div>

                    <div className="cust-tbl-desktop">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>{t('SMS')}</th>
                                    <th>{t('Type')}</th>
                                    <th className="num">{t('Was sent')}</th>
                                    <th className="num">{t('Delivered')}</th>
                                    <th className="num">{t('Delivered sales')}</th>
                                    <th className="num">{t('SMS cost')}</th>
                                    <th className="num">{t('Profit / Net')}</th>
                                    <th>{t('Verdict')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => {
                                    const rowHasProfit = r.has_complete_cost && r.profit !== null;
                                    const rowVal = rowHasProfit ? r.profit : r.sales_minus_sms;
                                    return (
                                        <tr key={`${r.type}:${r.key}`}>
                                            <td>
                                                {r.type === 'campaign' ? (
                                                    <Link href={`/marketing/campaigns/${r.key}`} style={{ fontWeight: 600, color: 'var(--sn-acc, #411550)', textDecoration: 'none' }}>
                                                        {r.label}
                                                    </Link>
                                                ) : (
                                                    <div style={{ fontWeight: 600 }}>{r.label}</div>
                                                )}
                                                {(Number(r.coupon_orders || 0) > 0 || Number(r.last_touch_orders || 0) > 0) && (
                                                    <div className="hrm-person-sub sn-mono">
                                                        {r.coupon_orders > 0 ? `${t('Coupon')}: ${r.coupon_orders} · ` : ''}
                                                        {r.last_touch_orders > 0 ? `${t('Last touch')}: ${r.last_touch_orders}` : ''}
                                                    </div>
                                                )}
                                            </td>
                                            <td>
                                                <span className={`hrm-chip ${r.type === 'campaign' ? 'blue' : 'grey'}`}>
                                                    {r.type === 'campaign' ? t('Campaign') : t('Automation')}
                                                </span>
                                            </td>
                                            <td className="num sn-mono">{t(':count people', { count: fmtNum(r.sent) })}</td>
                                            <td className="num sn-mono">
                                                <b>{fmtNum(r.orders)}</b>
                                                {(Number(r.pending_orders || 0) > 0 || Number(r.cancelled_returned_orders || 0) > 0) && (
                                                    <div className="hrm-person-sub">
                                                        {r.pending_orders > 0 ? `${r.pending_orders}P ` : ''}
                                                        {r.cancelled_returned_orders > 0 ? `${r.cancelled_returned_orders}C/R` : ''}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="num sn-mono">{fmt(r.sales)}</td>
                                            <td className="num sn-mono">{fmt(r.sms_cost)}</td>
                                            <td
                                                className="num sn-mono"
                                                style={{ fontWeight: 700, color: Number(rowVal) < 0 ? 'var(--bad)' : 'var(--ok)' }}
                                            >
                                                <div>{fmtSignedMoney(rowVal)}</div>
                                                {!rowHasProfit && <div className="hrm-person-sub">SMS খরচ বাদে বিক্রি</div>}
                                            </td>
                                            <td>
                                                {rowHasProfit ? (
                                                    <Verdict profit={r.profit} />
                                                ) : (
                                                    <span className="hrm-chip amber">SMS খরচ বাদে বিক্রি</span>
                                                )}
                                            </td>
                                        </tr>
                                    );
                                })}
                                {rows.length === 0 && (
                                    <tr>
                                        <td colSpan={8} className="hrm-empty-cell">
                                            {t('No marketing SMS was sent in this period.')}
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
                            return (
                                <div key={`${r.type}:${r.key}`} className="cust-mob-card">
                                    <div className="cust-mob-top">
                                        <div>
                                            <b>{r.label}</b>
                                            <div className="hrm-person-sub">
                                                {r.type === 'campaign' ? t('Campaign') : t('Automation')} · {t(':count people', { count: fmtNum(r.sent) })}
                                            </div>
                                        </div>
                                        <b
                                            className="sn-mono"
                                            style={{ color: Number(rowVal) < 0 ? 'var(--bad)' : 'var(--ok)' }}
                                        >
                                            {fmtSignedMoney(rowVal)}
                                        </b>
                                    </div>
                                    <div className="cust-mob-grid">
                                        <div><span>{t('Delivered')}</span><b className="sn-mono">{fmtNum(r.orders)}</b></div>
                                        <div><span>{t('Sales')}</span><b className="sn-mono">{fmt(r.sales)}</b></div>
                                        <div><span>{t('SMS cost')}</span><b className="sn-mono">{fmt(r.sms_cost)}</b></div>
                                    </div>
                                    <div className="cust-mob-foot">
                                        {rowHasProfit ? <Verdict profit={r.profit} /> : <span className="hrm-chip amber">SMS খরচ বাদে বিক্রি</span>}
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
                        {t('Rule: matching campaign coupon gets credit first (even from another phone number). Otherwise the last marketing SMS sent within :days days gets credit. Transactional SMS (thank-you, courier, delivered) never earn credit. Only Delivered orders count in sales; if product cost is missing, profit is not guessed and sales minus SMS cost is shown instead.', {
                            days: fmtNum(window_days),
                        })}
                    </span>
                </div>
            </div>
        </AppLayout>
    );
}
