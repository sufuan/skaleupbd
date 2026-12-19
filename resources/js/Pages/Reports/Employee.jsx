import React, { useMemo } from 'react';
import { Head, Link } from '@inertiajs/react';
import { Users, CheckCircle2, RotateCcw, CalendarCheck, ArrowRight } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { RepHead, ReportBarChart, fmtNum } from './parts';
import { reconcileEmployeeRows } from '@/lib/step12Modules';

export default function EmployeeReport({ preset = 'month', rows = [] }) {
    const rec = useMemo(() => reconcileEmployeeRows(rows), [rows]);

    const chartItems = useMemo(
        () =>
            rows.map((r, i) => ({
                key: `${r.name}-${i}`,
                label: r.name,
                value: Number(r.processed || 0),
                displayValue: `${fmtNum(r.processed)} ${t('orders')}`,
                secondary: `${r.delivered_pct}% ${t('delivered')} · ${r.return_pct}% ${t('returned')}`,
                tone: Number(r.return_pct) >= 12 ? 'warn' : 'ok',
            })),
        [rows],
    );

    return (
        <AppLayout title={t('Team report')}>
            <Head title={t('Team report')} />

            <div className="fin-page">
                <RepHead
                    title="Team report"
                    sub="Orders handled, delivery success rate, and return rate for each team member."
                    preset={preset}
                    base="/reports/employee"
                    exportKey="employee"
                />

                <section className="fin-kpi-grid fin-kpi-3">
                    <div className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Total orders processed')}</span>
                            <Users size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val">{fmtNum(rec.totalProcessed)}</div>
                        <div className="fin-kpi-meta">{rows.length} {t('active staff')}</div>
                    </div>

                    <div className="card fin-kpi-card tone-ok">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Team delivery rate')}</span>
                            <CheckCircle2 size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val pos">{rec.avgDeliveredPct}%</div>
                        <div className="fin-kpi-meta">{t('Weighted across staff orders')}</div>
                    </div>

                    <div className="card fin-kpi-card tone-warn">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Team return rate')}</span>
                            <RotateCcw size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-val warn">{rec.avgReturnPct}%</div>
                        <div className="fin-kpi-meta">{t('Returns on processed orders')}</div>
                    </div>
                </section>

                <ReportBarChart
                    title={t('Orders processed by staff')}
                    subtitle={t('Matches the team performance table below 100%')}
                    items={chartItems}
                />

                <section className="card fin-card">
                    <div className="fin-card-head">
                        <div>
                            <h3>{t('Staff performance')}</h3>
                            <p className="muted">{t('Track who confirms clean orders with high delivery and low returns')}</p>
                        </div>
                        <Link href="/hrm/attendance" className="fin-link-sm no-print">
                            <CalendarCheck size={14} />
                            <span>{t('Attendance & payroll')}</span>
                            <ArrowRight size={13} />
                        </Link>
                    </div>

                    {rows.length === 0 ? (
                        <div className="fin-empty">
                            <h4>{t('No staff order activity in this period')}</h4>
                            <p className="muted">{t('Assign orders to team members to track delivery and return quality.')}</p>
                        </div>
                    ) : (
                        <>
                            <div className="fin-table-wrap">
                                <table className="table">
                                    <thead>
                                        <tr>
                                            <th>{t('Staff member')}</th>
                                            <th className="num">{t('Orders processed')}</th>
                                            <th className="num">{t('Delivered %')}</th>
                                            <th className="num">{t('Return %')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((r, i) => (
                                            <tr key={`${r.name}-${i}`}>
                                                <td><strong>{r.name}</strong></td>
                                                <td className="num fin-amt">{fmtNum(r.processed)}</td>
                                                <td className="num pos">{r.delivered_pct}%</td>
                                                <td className={`num ${Number(r.return_pct) >= 12 ? 'neg' : 'muted'}`}>
                                                    {r.return_pct}%
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <th>{t('Team total / weighted avg')}</th>
                                            <th className="num">{fmtNum(rec.totalProcessed)}</th>
                                            <th className="num pos">{rec.avgDeliveredPct}%</th>
                                            <th className="num">{rec.avgReturnPct}%</th>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>

                            <div className="fin-mobile-cards">
                                {rows.map((r, i) => (
                                    <div key={`${r.name}-${i}`} className="fin-m-card">
                                        <div className="fin-m-top">
                                            <strong>{r.name}</strong>
                                            <strong className="fin-amt">{fmtNum(r.processed)} {t('orders')}</strong>
                                        </div>
                                        <div className="fin-m-sub">
                                            <span className="pos">{t('Delivered')}: {r.delivered_pct}%</span>
                                            <span className={Number(r.return_pct) >= 12 ? 'neg' : 'muted'}>
                                                {t('Return')}: {r.return_pct}%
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
