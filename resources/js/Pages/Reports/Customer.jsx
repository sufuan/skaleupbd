import React, { useMemo } from 'react';
import { Head, Link } from '@inertiajs/react';
import { Users, UserPlus, Repeat, Wallet, ArrowRight } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { RepHead, ReportBarChart, fmt, fmtNum } from './parts';

export default function CustomerReport({ preset = 'month', kpis = {}, rows = [] }) {
    const chartItems = useMemo(
        () =>
            rows.map((r, i) => ({
                key: `${r.name}-${i}`,
                label: r.name,
                value: Number(r.spent || 0),
                displayValue: fmt(r.spent),
                secondary: `${fmtNum(r.orders)} ${t('orders')}`,
                tone: 'brand',
            })),
        [rows],
    );

    const topSpentSum = useMemo(() => rows.reduce((s, r) => s + Number(r.spent || 0), 0), [rows]);
    const topOrdersSum = useMemo(() => rows.reduce((s, r) => s + Number(r.orders || 0), 0), [rows]);

    return (
        <AppLayout title={t('Customer report')}>
            <Head title={t('Customer report')} />

            <div className="fin-page">
                <RepHead
                    title="Customer report"
                    sub="Active buyers, first-time vs repeat customers, average order value, and top spenders."
                    preset={preset}
                    base="/reports/customer"
                    exportKey="customer"
                />

                <section className="fin-kpi-grid">
                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Total customers')}</span>
                            <Users size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val">{fmtNum(kpis.total)}</div>
                        <div className="fin-kpi-meta">{t('Unique buyers in period')}</div>
                    </div>

                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('New customers')}</span>
                            <UserPlus size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val">{fmtNum(kpis.new)}</div>
                        <div className="fin-kpi-meta">{t('First-time orders')}</div>
                    </div>

                    <div className="card fin-kpi-card tone-ok">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Repeat buyers')}</span>
                            <Repeat size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val pos">{kpis.repeat_pct ?? 0}%</div>
                        <div className="fin-kpi-meta">{t('Customers who came back')}</div>
                    </div>

                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Average order value')}</span>
                            <Wallet size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val">{fmt(kpis.avg_value)}</div>
                        <div className="fin-kpi-meta">{t('Per active customer')}</div>
                    </div>
                </section>

                <ReportBarChart
                    title={t('Top customers by spend')}
                    subtitle={t('Matches the top customers table below 100%')}
                    items={chartItems}
                />

                <section className="card fin-card">
                    <div className="fin-card-head">
                        <div>
                            <h3>{t('Top customers')}</h3>
                            <p className="muted">{t('Your highest-value repeat buyers this period')}</p>
                        </div>
                        <Link href="/customers" className="fin-link-sm no-print">
                            <span>{t('All customers')}</span>
                            <ArrowRight size={13} />
                        </Link>
                    </div>

                    {rows.length === 0 ? (
                        <div className="fin-empty">
                            <h4>{t('No customer purchases in this period')}</h4>
                            <p className="muted">{t('Top customers appear here once orders are completed.')}</p>
                        </div>
                    ) : (
                        <>
                            <div className="fin-table-wrap">
                                <table className="table">
                                    <thead>
                                        <tr>
                                            <th>{t('Customer')}</th>
                                            <th className="num">{t('Orders')}</th>
                                            <th className="num">{t('Total spent')}</th>
                                            <th className="num">{t('Avg / order')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((r, i) => (
                                            <tr key={`${r.name}-${i}`}>
                                                <td><strong>{r.name}</strong></td>
                                                <td className="num">{fmtNum(r.orders)}</td>
                                                <td className="num fin-amt">{fmt(r.spent)}</td>
                                                <td className="num muted">
                                                    {r.orders > 0 ? fmt(Number(r.spent || 0) / Number(r.orders)) : '৳0'}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <th>{t('Top customers subtotal')}</th>
                                            <th className="num">{fmtNum(topOrdersSum)}</th>
                                            <th className="num">{fmt(topSpentSum)}</th>
                                            <th className="num">
                                                {topOrdersSum > 0 ? fmt(topSpentSum / topOrdersSum) : '৳0'}
                                            </th>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>

                            <div className="fin-mobile-cards">
                                {rows.map((r, i) => (
                                    <div key={`${r.name}-${i}`} className="fin-m-card">
                                        <div className="fin-m-top">
                                            <strong>{r.name}</strong>
                                            <strong className="fin-amt">{fmt(r.spent)}</strong>
                                        </div>
                                        <div className="fin-m-sub">
                                            <span>{fmtNum(r.orders)} {t('orders')}</span>
                                            <span>{t('Avg')}: {r.orders > 0 ? fmt(Number(r.spent || 0) / Number(r.orders)) : '৳0'}</span>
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
