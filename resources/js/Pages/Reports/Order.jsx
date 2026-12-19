import React, { useMemo } from 'react';
import { Head } from '@inertiajs/react';
import { ShoppingBag, CheckCircle2, RotateCcw, XCircle } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { RepHead, ReportBarChart, fmt, fmtNum } from './parts';
import { reconcileOrderRows } from '@/lib/step12Modules';

export default function OrderReport({ preset = 'month', kpis = {}, rows = [] }) {
    const rec = useMemo(() => reconcileOrderRows(rows), [rows]);

    const chartItems = useMemo(
        () =>
            rows.map((r) => ({
                key: r.source,
                label: r.source,
                value: Number(r.sales || 0),
                displayValue: fmt(r.sales),
                secondary: `${fmtNum(r.orders)} ${t('orders')} · ${r.delivered_pct}% ${t('delivered')}`,
                tone: 'brand',
            })),
        [rows],
    );

    return (
        <AppLayout title={t('Order report')}>
            <Head title={t('Order report')} />

            <div className="fin-page">
                <RepHead
                    title="Order report"
                    sub="Orders, delivery success, return rate, and delivered sales broken down by channel."
                    preset={preset}
                    base="/reports/order"
                    exportKey="order"
                />

                <section className="fin-kpi-grid">
                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Total orders')}</span>
                            <ShoppingBag size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val">{fmtNum(kpis.total)}</div>
                        <div className="fin-kpi-meta">{fmt(rec.totalSales)} {t('delivered sales')}</div>
                    </div>

                    <div className="card fin-kpi-card tone-ok">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Delivered')}</span>
                            <CheckCircle2 size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val pos">{kpis.delivered_pct ?? 0}%</div>
                        <div className="fin-kpi-meta">{t('Completed deliveries')}</div>
                    </div>

                    <div className="card fin-kpi-card tone-warn">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Returned (RTO)')}</span>
                            <RotateCcw size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val warn">{kpis.returned_pct ?? 0}%</div>
                        <div className="fin-kpi-meta">{t('Parcels returned by courier')}</div>
                    </div>

                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Cancelled')}</span>
                            <XCircle size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val neg">{kpis.cancelled_pct ?? 0}%</div>
                        <div className="fin-kpi-meta">{t('Cancelled before dispatch')}</div>
                    </div>
                </section>

                <ReportBarChart
                    title={t('Delivered sales by channel')}
                    subtitle={t('Matches the channel breakdown table below 100%')}
                    items={chartItems}
                />

                <section className="card fin-card">
                    <div className="fin-card-head">
                        <div>
                            <h3>{t('By sales channel')}</h3>
                            <p className="muted">{t('Where your orders come from and how reliably each channel delivers')}</p>
                        </div>
                    </div>

                    {rows.length === 0 ? (
                        <div className="fin-empty">
                            <h4>{t('No orders in this period')}</h4>
                            <p className="muted">{t('Switch the date range above or wait for new orders to arrive.')}</p>
                        </div>
                    ) : (
                        <>
                            <div className="fin-table-wrap">
                                <table className="table">
                                    <thead>
                                        <tr>
                                            <th>{t('Source')}</th>
                                            <th className="num">{t('Orders')}</th>
                                            <th className="num">{t('Delivered %')}</th>
                                            <th className="num">{t('Returned %')}</th>
                                            <th className="num">{t('Delivered sales')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((r) => (
                                            <tr key={r.source}>
                                                <td><strong>{r.source}</strong></td>
                                                <td className="num">{fmtNum(r.orders)}</td>
                                                <td className="num pos">{r.delivered_pct}%</td>
                                                <td className={`num ${Number(r.returned_pct) >= 10 ? 'neg' : 'muted'}`}>{r.returned_pct}%</td>
                                                <td className="num fin-amt">{fmt(r.sales)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <th>{t('Total')}</th>
                                            <th className="num">{fmtNum(rec.totalOrders)}</th>
                                            <th className="num pos">{rec.weightedDeliveredPct}%</th>
                                            <th className="num">{rec.weightedReturnedPct}%</th>
                                            <th className="num">{fmt(rec.totalSales)}</th>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>

                            <div className="fin-mobile-cards">
                                {rows.map((r) => (
                                    <div key={r.source} className="fin-m-card">
                                        <div className="fin-m-top">
                                            <strong>{r.source}</strong>
                                            <strong className="fin-amt">{fmt(r.sales)}</strong>
                                        </div>
                                        <div className="fin-m-sub">
                                            <span>{fmtNum(r.orders)} {t('orders')}</span>
                                            <span>
                                                <span className="pos">{r.delivered_pct}% {t('del.')}</span> · <span className="neg">{r.returned_pct}% {t('ret.')}</span>
                                            </span>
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
