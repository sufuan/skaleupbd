import React, { useMemo } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import {
    TrendingUp,
    TrendingDown,
    Percent,
    PackageCheck,
    ArrowUpRight,
    Info,
    Clock,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { RepHead, ReportBarChart, fmt, fmtSigned } from './parts';
import { reconcilePlRows, resolvePlTraceLink } from '@/lib/step12Modules';

export default function Pl({ preset = 'month', kpis = {}, rows = [], estimate_enabled = false, estimate }) {
    const rec = useMemo(() => reconcilePlRows(rows), [rows]);
    const profit = Number(kpis?.profit ?? rec.reportedNet ?? 0);
    const isLoss = profit < 0;

    const toggleEstimate = () => {
        router.post('/reports/pl/estimate', { enabled: !estimate_enabled }, { preserveScroll: true });
    };

    const chartItems = useMemo(
        () =>
            rows.map((r, i) => ({
                key: `${r.label}-${i}`,
                label: t(r.label),
                value: Number(r.amount || 0),
                displayValue: r.total ? fmtSigned(r.amount) : (Number(r.amount) < 0 ? fmtSigned(r.amount) : fmt(r.amount)),
                tone: r.total ? (Number(r.amount) < 0 ? 'bad' : 'ok') : (Number(r.amount) < 0 ? 'bad' : 'ok'),
                highlight: Boolean(r.total),
            })),
        [rows],
    );

    return (
        <AppLayout title={t('Profit & Loss')}>
            <Head title={t('Profit & Loss')} />

            <div className="fin-page">
                <RepHead
                    title="Profit & Loss"
                    sub="Real profit from delivered orders only — product cost, courier fees, return loss, ad spend, salary, and expenses."
                    preset={preset}
                    base="/reports"
                    exportKey="pl"
                />

                {/* 4 Hero KPIs */}
                <section className="fin-kpi-grid" aria-label={t('Profit and loss summary')}>
                    <Link href="/reports/order" className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Delivered sales')}</span>
                            <PackageCheck size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val">{fmt(kpis.sales)}</div>
                        <div className="fin-kpi-meta">{t('Delivered orders only — never pending')}</div>
                    </Link>

                    <div className={`card fin-kpi-card ${isLoss ? 'tone-bad' : 'tone-ok'}`}>
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{isLoss ? t('Net loss') : t('Net profit')}</span>
                            {isLoss ? <TrendingDown size={17} strokeWidth={2} /> : <TrendingUp size={17} strokeWidth={2} />}
                        </div>
                        <div className={`fin-kpi-val ${isLoss ? 'neg' : 'pos'}`}>
                            {fmtSigned(profit)}
                        </div>
                        <div className="fin-kpi-meta">
                            {isLoss ? t('Costs exceeded delivered revenue') : t('Exact sum of P&L lines below')}
                        </div>
                    </div>

                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Net profit margin')}</span>
                            <Percent size={17} strokeWidth={2} />
                        </div>
                        <div className={`fin-kpi-val ${Number(kpis.margin) < 0 ? 'neg' : ''}`}>
                            {kpis.margin ?? 0}%
                        </div>
                        <div className="fin-kpi-meta">{t('Net profit divided by delivered sales')}</div>
                    </div>

                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Avg profit / order')}</span>
                        </div>
                        <div className={`fin-kpi-val ${Number(kpis.avg_profit) < 0 ? 'neg' : 'pos'}`}>
                            {fmtSigned(kpis.avg_profit)}
                        </div>
                        <div className="fin-kpi-meta">{t('Per delivered order')}</div>
                    </div>
                </section>

                {/* Honest Accounting Rules Note */}
                <div className="fin-rule-note">
                    <Info size={15} strokeWidth={2} aria-hidden="true" />
                    <span>
                        {t('Revenue counts Delivered orders only. Scalenow points are never mixed into money. Opening cash before Scalenow is excluded from operating profit.')}
                    </span>
                </div>

                {/* Chart matching P&L rows 1:1 */}
                {rows.length > 0 && (
                    <ReportBarChart
                        title={t('Where every taka went')}
                        subtitle={t('Bars match the Profit & Loss statement below line-for-line')}
                        items={chartItems}
                    />
                )}

                {/* Traceable P&L Statement */}
                <section className="card fin-card">
                    <div className="fin-card-head">
                        <div>
                            <h3>{t('Full statement')}</h3>
                            <p className="muted">{t('Click any line to inspect its source ledger or report')}</p>
                        </div>
                    </div>

                    {rows.length === 0 ? (
                        <div className="fin-empty">
                            <h4>{t('No delivered sales or expenses in this period')}</h4>
                            <p className="muted">{t('Once orders are delivered or expenses are recorded, your real Profit & Loss appears here.')}</p>
                        </div>
                    ) : (
                        <>
                            <div className="fin-table-wrap">
                                <table className="table rep-pl-table">
                                    <thead>
                                        <tr>
                                            <th>{t('Line item')}</th>
                                            <th className="num">{t('Amount')}</th>
                                            <th className="num no-print">{t('Source')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((r, i) => {
                                            const amt = Number(r.amount || 0);
                                            const trace = resolvePlTraceLink(r.label);
                                            return (
                                                <tr key={`${r.label}-${i}`} className={r.total ? `rep-pl-total ${amt < 0 ? 'loss' : 'profit'}` : ''}>
                                                    <td>
                                                        {r.total ? <strong>{t(r.label)}</strong> : t(r.label)}
                                                    </td>
                                                    <td className={`num fin-amt ${amt < 0 ? 'neg' : r.total ? 'pos' : ''}`}>
                                                        {r.total ? fmtSigned(amt) : (amt < 0 ? fmtSigned(amt) : fmt(amt))}
                                                    </td>
                                                    <td className="num no-print">
                                                        {!r.total ? (
                                                            <Link href={trace.href} className="fin-link-sm">
                                                                <span>{t(trace.label)}</span>
                                                                <ArrowUpRight size={13} />
                                                            </Link>
                                                        ) : (
                                                            <span className="muted">{t('Reconciled total')}</span>
                                                        )}
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            <div className="fin-mobile-cards">
                                {rows.map((r, i) => {
                                    const amt = Number(r.amount || 0);
                                    const trace = resolvePlTraceLink(r.label);
                                    return (
                                        <div key={`${r.label}-${i}`} className={`fin-m-card ${r.total ? 'rep-m-total' : ''}`}>
                                            <div className="fin-m-top">
                                                <strong>{t(r.label)}</strong>
                                                <span className={`fin-amt ${amt < 0 ? 'neg' : r.total ? 'pos' : ''}`}>
                                                    {r.total ? fmtSigned(amt) : (amt < 0 ? fmtSigned(amt) : fmt(amt))}
                                                </span>
                                            </div>
                                            {!r.total && (
                                                <div className="fin-m-sub">
                                                    <Link href={trace.href} className="fin-link-sm">
                                                        <span>{t(trace.label)}</span>
                                                        <ArrowUpRight size={12} />
                                                    </Link>
                                                </div>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </section>

                {/* Separate In-Transit Estimate (never mixed into real profit) */}
                <section className="card fin-card no-print">
                    <div className="fin-card-head">
                        <div>
                            <h3>{t('In-transit estimate (separate from real profit)')}</h3>
                            <p className="muted">
                                {t('Optional forecast for orders still on the road with couriers — never added to your real net profit above.')}
                            </p>
                        </div>
                        <button
                            type="button"
                            role="switch"
                            aria-checked={Boolean(estimate_enabled)}
                            className={`btn sm ${estimate_enabled ? 'primary' : 'ghost'}`}
                            onClick={toggleEstimate}
                        >
                            <span>{estimate_enabled ? t('Showing estimate') : t('Show estimate')}</span>
                        </button>
                    </div>

                    {estimate_enabled && estimate && (
                        <div className="rep-estimate-box">
                            <Clock size={18} strokeWidth={2} aria-hidden="true" />
                            <div>
                                <strong>
                                    {estimate.pending_orders} {t('orders on the road')} · {t('Expected extra profit')}: {fmtSigned(estimate.expected_profit)}
                                </strong>
                                <p className="muted">
                                    {t('Based on your recent delivery success rate of')} {estimate.delivery_rate}%. {t('Becomes real profit only after courier confirms delivery.')}
                                </p>
                            </div>
                        </div>
                    )}
                </section>

                {/* Drill-down footer links */}
                <div className="rep-footer-links no-print">
                    <Link href="/reports/order" className="btn ghost sm">{t('Order report')}</Link>
                    <Link href="/reports/product" className="btn ghost sm">{t('Product profitability')}</Link>
                    <Link href="/finance/income-expense" className="btn ghost sm">{t('All expenses')}</Link>
                    <Link href="/finance" className="btn ghost sm">{t('Finance dashboard')}</Link>
                </div>
            </div>
        </AppLayout>
    );
}
