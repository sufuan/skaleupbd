import React, { useMemo } from 'react';
import { Head } from '@inertiajs/react';
import { Package, TrendingUp, Percent, AlertTriangle } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { RepHead, ReportBarChart, fmt, fmtNum, fmtSigned } from './parts';
import { reconcileProductRows } from '@/lib/step12Modules';

export default function ProductReport({ preset = 'month', rows = [], worst }) {
    const rec = useMemo(() => reconcileProductRows(rows), [rows]);

    const chartItems = useMemo(
        () =>
            rows.map((r) => ({
                key: r.product,
                label: r.product,
                value: Number(r.profit || 0),
                displayValue: fmtSigned(r.profit),
                secondary: `${r.margin}% ${t('margin')} · ${fmtNum(r.qty)} ${t('sold')}`,
                tone: Number(r.profit) < 0 ? 'bad' : Number(r.margin) < 20 ? 'warn' : 'ok',
            })),
        [rows],
    );

    return (
        <AppLayout title={t('Product report')}>
            <Head title={t('Product report')} />

            <div className="fin-page">
                <RepHead
                    title="Product report"
                    sub="Delivered units, revenue, gross profit, and margin for each product."
                    preset={preset}
                    base="/reports/product"
                    exportKey="product"
                />

                {worst && rows.length > 0 && (
                    <div className="fin-alert-banner warn" role="status">
                        <div className="fin-alert-body">
                            <AlertTriangle size={18} strokeWidth={2} aria-hidden="true" />
                            <div>
                                <strong>{t('Lowest margin product')}: {worst}</strong>
                                <p>{t('Review purchase cost, selling price, or return rate on this item before increasing ad spend.')}</p>
                            </div>
                        </div>
                    </div>
                )}

                <section className="fin-kpi-grid">
                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Units delivered')}</span>
                            <Package size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val">{fmtNum(rec.totalQty)}</div>
                        <div className="fin-kpi-meta">{rows.length} {t('products sold')}</div>
                    </div>

                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Delivered revenue')}</span>
                        </div>
                        <div className="fin-kpi-val">{fmt(rec.totalRevenue)}</div>
                        <div className="fin-kpi-meta">{t('Sum of rows below')}</div>
                    </div>

                    <div className={`card fin-kpi-card ${rec.totalProfit < 0 ? 'tone-bad' : 'tone-ok'}`}>
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Gross product profit')}</span>
                            <TrendingUp size={17} strokeWidth={2} />
                        </div>
                        <div className={`fin-kpi-val ${rec.totalProfit < 0 ? 'neg' : 'pos'}`}>
                            {fmtSigned(rec.totalProfit)}
                        </div>
                        <div className="fin-kpi-meta">{t('Before ads, rent & salaries')}</div>
                    </div>

                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Blended margin')}</span>
                            <Percent size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val">{rec.blendedMarginPct}%</div>
                        <div className="fin-kpi-meta">{t('Weighted across products')}</div>
                    </div>
                </section>

                <ReportBarChart
                    title={t('Profit by product')}
                    subtitle={t('Bars match the product profitability table below 100%')}
                    items={chartItems}
                />

                <section className="card fin-card">
                    <div className="fin-card-head">
                        <div>
                            <h3>{t('Product profitability')}</h3>
                            <p className="muted">{t('Delivered quantity, revenue, profit, and margin')}</p>
                        </div>
                    </div>

                    {rows.length === 0 ? (
                        <div className="fin-empty">
                            <h4>{t('No delivered products in this period')}</h4>
                            <p className="muted">{t('Products appear here once orders are marked delivered.')}</p>
                        </div>
                    ) : (
                        <>
                            <div className="fin-table-wrap">
                                <table className="table">
                                    <thead>
                                        <tr>
                                            <th>{t('Product')}</th>
                                            <th className="num">{t('Sold')}</th>
                                            <th className="num">{t('Revenue')}</th>
                                            <th className="num">{t('Profit')}</th>
                                            <th className="num">{t('Margin')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((r, i) => (
                                            <tr key={`${r.product}-${i}`}>
                                                <td>
                                                    <strong>{r.product}</strong>
                                                    {worst && r.product === worst && (
                                                        <span className="fin-kind-pill warn" style={{ marginLeft: 8 }}>
                                                            {t('Lowest margin')}
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="num">{fmtNum(r.qty)}</td>
                                                <td className="num">{fmt(r.revenue)}</td>
                                                <td className={`num fin-amt ${Number(r.profit) < 0 ? 'neg' : 'pos'}`}>
                                                    {fmtSigned(r.profit)}
                                                </td>
                                                <td className={`num ${Number(r.margin) < 20 ? 'warn' : ''}`}>{r.margin}%</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <th>{t('Total')}</th>
                                            <th className="num">{fmtNum(rec.totalQty)}</th>
                                            <th className="num">{fmt(rec.totalRevenue)}</th>
                                            <th className={`num ${rec.totalProfit < 0 ? 'neg' : 'pos'}`}>{fmtSigned(rec.totalProfit)}</th>
                                            <th className="num">{rec.blendedMarginPct}%</th>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>

                            <div className="fin-mobile-cards">
                                {rows.map((r, i) => (
                                    <div key={`${r.product}-${i}`} className="fin-m-card">
                                        <div className="fin-m-top">
                                            <strong>{r.product}</strong>
                                            <span className={`fin-amt ${Number(r.profit) < 0 ? 'neg' : 'pos'}`}>
                                                {fmtSigned(r.profit)}
                                            </span>
                                        </div>
                                        <div className="fin-m-sub">
                                            <span>{fmtNum(r.qty)} {t('sold')} · {t('Rev')}: {fmt(r.revenue)}</span>
                                            <span>{r.margin}% {t('margin')}</span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
