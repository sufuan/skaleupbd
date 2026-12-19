import { Head, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { BarChart3, Info, ShoppingBag, TrendingUp, Wallet } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { Verdict, fmt, fmtNum } from './parts';
import { t } from '@/lib/i18n';

const PRESETS = [['today', 'Today'], ['7d', 'Last 7 days'], ['month', 'This month'], ['custom', 'Custom dates']];

export default function Report({
    rows = [],
    totals = { sent: 0, orders: 0, sales: 0, sms_cost: 0, profit: 0 },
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

    return (
        <AppLayout title={t('SMS Report')}>
            <Head title={t('Marketing - SMS Report')} />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('SMS Report')}</h1>
                        <p className="sn-page-sub">
                            {t('How much orders grew by sending SMS - campaigns and automation, all accounts in one place. Which SMS is earning money and which is going to waste is clear right here.')}
                        </p>
                    </div>
                </div>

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
                            <span className="hrm-kpi-lbl">{t('Sales that came from SMS')}</span>
                            <span className="hrm-kpi-ic blue"><ShoppingBag size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{fmt(totals.sales)}</div>
                        <div className="hrm-kpi-sub">{t(':count orders attributed', { count: fmtNum(totals.orders) })}</div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('Net profit after SMS')}</span>
                            <span className={`hrm-kpi-ic ${Number(totals.profit) >= 0 ? 'green' : 'red'}`}>
                                <TrendingUp size={16} />
                            </span>
                        </div>
                        <div className={`hrm-kpi-val sn-mono ${Number(totals.profit) >= 0 ? 'green' : 'red'}`}>
                            {Number(totals.profit) < 0 ? `−${fmt(Math.abs(totals.profit))}` : fmt(totals.profit)}
                        </div>
                        <div className="hrm-kpi-sub">{t('Net profit after SMS (order profit − SMS cost)')}</div>
                    </div>
                </div>

                {rows.length > 0 && (
                    <div className="sn-card hrm-section-card">
                        <div className="hrm-card-head">
                            <div className="hrm-dept-title-wrap">
                                <span className="hrm-dept-ic"><BarChart3 size={16} /></span>
                                <div>
                                    <h4>{t('Sales return by SMS campaign & automation')}</h4>
                                    <p>{t('Direct comparison of attributed sales against SMS cost.')}</p>
                                </div>
                            </div>
                        </div>
                        <div className="mkt-roi-bars">
                            {rows.map((r) => {
                                const w = Math.max(4, Math.round(((Number(r.sales) || 0) / maxSales) * 100));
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
                                                    background: Number(r.profit) > 0 ? 'var(--ok)' : 'var(--bad)',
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
                                    <th className="num">{t('Orders came')}</th>
                                    <th className="num">{t('Sales')}</th>
                                    <th className="num">{t('SMS cost')}</th>
                                    <th className="num">{t('Net profit')}</th>
                                    <th>{t('Verdict')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => (
                                    <tr key={`${r.type}:${r.key}`}>
                                        <td style={{ fontWeight: 600 }}>{r.label}</td>
                                        <td>
                                            <span className={`hrm-chip ${r.type === 'campaign' ? 'blue' : 'grey'}`}>
                                                {r.type === 'campaign' ? t('Campaign') : t('Automation')}
                                            </span>
                                        </td>
                                        <td className="num sn-mono">{t(':count people', { count: fmtNum(r.sent) })}</td>
                                        <td className="num sn-mono">{t(':count pcs', { count: fmtNum(r.orders) })}</td>
                                        <td className="num sn-mono">{fmt(r.sales)}</td>
                                        <td className="num sn-mono">{fmt(r.sms_cost)}</td>
                                        <td
                                            className="num sn-mono"
                                            style={{ fontWeight: 700, color: Number(r.profit) < 0 ? 'var(--bad)' : 'var(--ok)' }}
                                        >
                                            {Number(r.profit) < 0 ? `−${fmt(Math.abs(r.profit))}` : fmt(r.profit)}
                                        </td>
                                        <td><Verdict profit={r.profit} /></td>
                                    </tr>
                                ))}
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
                        {rows.map((r) => (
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
                                        style={{ color: Number(r.profit) < 0 ? 'var(--bad)' : 'var(--ok)' }}
                                    >
                                        {Number(r.profit) < 0 ? `−${fmt(Math.abs(r.profit))}` : fmt(r.profit)}
                                    </b>
                                </div>
                                <div className="cust-mob-grid">
                                    <div><span>{t('Orders came')}</span><b className="sn-mono">{fmtNum(r.orders)}</b></div>
                                    <div><span>{t('Sales')}</span><b className="sn-mono">{fmt(r.sales)}</b></div>
                                    <div><span>{t('SMS cost')}</span><b className="sn-mono">{fmt(r.sms_cost)}</b></div>
                                </div>
                                <div className="cust-mob-foot">
                                    <Verdict profit={r.profit} />
                                </div>
                            </div>
                        ))}
                        {rows.length === 0 && (
                            <div className="cust-empty-inline">{t('No marketing SMS was sent in this period.')}</div>
                        )}
                    </div>
                </div>

                <div className="mkt-rule-footnote">
                    <Info size={15} strokeWidth={2} />
                    <span>
                        {t('Rule: if a customer orders within :days days of getting the SMS, the order is counted in the name of that SMS. If several SMS went in this time, the last one gets it. Order-news SMS (thank-you · courier-sent news · delivered thank-you) are not for growing orders - they are not counted in this report. Net profit = the profit of those orders (counted as delivered) − SMS cost.', {
                            days: fmtNum(window_days),
                        })}
                    </span>
                </div>
            </div>
        </AppLayout>
    );
}
