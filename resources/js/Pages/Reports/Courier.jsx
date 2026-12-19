import { useMemo } from 'react';
import { Head, Link } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, EmptyState } from '@/Components/UI/DesignSystem';
import { CourierChip } from '@/Components/Delivery/CourierBadge';
import { SuccessRing, fmtInt } from '@/Pages/Orders/ui';
import { computeConnectedCourierPerformance } from '@/Pages/Delivery/deliveryHelpers';
import { RepHead, ReportBarChart } from './parts';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { Award, Truck } from 'lucide-react';

export default function Courier({ preset, word, rows = [], best = null, connectedCouriers = [] }) {
    const perf = useMemo(
        () => computeConnectedCourierPerformance({
            reportRows: rows,
            connectedCouriers,
        }),
        [rows, connectedCouriers],
    );

    const bestName = best || perf.bestCourier;

    const chartItems = useMemo(
        () =>
            perf.rows.map((r) => ({
                key: r.key,
                label: r.courier,
                value: Number(r.successRate || 0),
                displayValue: toLocaleDigits(`${r.successRate}%`),
                secondary: `${t(':count pcs', { count: fmtInt(r.sent) })} · ${toLocaleDigits(`${r.returnRate}%`)} ${t('returned')}`,
                tone: Number(r.returnRate) <= 6 ? 'ok' : Number(r.returnRate) <= 12 ? 'brand' : 'warn',
            })),
        [perf.rows],
    );

    return (
        <AppLayout title={t('Courier Report')}>
            <Head title={t('Reports - Courier Report')} />
            <div className="dlv-pg">
                <RepHead
                    title={t('Courier Report')}
                    sub={t('Success rate and delivery speed per connected courier — only your active connected couriers appear here. Settlement money lives in Delivery → Courier Ledger.')}
                    preset={preset}
                    base="/reports/courier"
                    exportKey="courier"
                />

                {bestName && perf.rows.length > 0 && (
                    <div className="dlv-perf-best">
                        <Award size={18} style={{ color: 'var(--sn-acc)', flexShrink: 0 }} aria-hidden="true" />
                        <span>
                            {t(word)} {t('is the best:')} <strong>{bestName}</strong> — {t('highest delivery success rate and fastest average time.')}
                        </span>
                    </div>
                )}

                {perf.rows.length > 0 && (
                    <ReportBarChart
                        title={t('Delivery success by courier')}
                        subtitle={t('Bars match the connected courier table below 100%')}
                        items={chartItems}
                    />
                )}

                <Card>
                    {perf.rows.length === 0 ? (
                        <EmptyState
                            icon={Truck}
                            title={t('No parcel was sent in this period.')}
                            description={t('Book parcels via your connected couriers to track delivery success rates and speed.')}
                            action={(
                                <Link href="/delivery/ready" className="sn-btn sn-btn-pri sn-btn-sm">
                                    {t('Go to Ready to Ship')}
                                </Link>
                            )}
                        />
                    ) : (
                        <>
                            <div className="ord-table-wrap">
                                <table className="ord-tbl">
                                    <thead>
                                        <tr>
                                            <th>{t('Courier')}</th>
                                            <th>{t('Sent')}</th>
                                            <th>{t('Success Rate')}</th>
                                            <th>{t('Return Rate')}</th>
                                            <th>{t('Average time')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {perf.rows.map((r) => (
                                            <tr key={r.key}>
                                                <td><CourierChip name={r.courier} /></td>
                                                <td className="sn-num font-bold">{t(':count pcs', { count: fmtInt(r.sent) })}</td>
                                                <td>
                                                    <div className="flex items-center gap-2">
                                                        <SuccessRing rate={r.successRate} size={36} />
                                                        <span className="text-[12px] text-[var(--mut)] sn-num">
                                                            {toLocaleDigits(`${r.delivered}/${r.resolvedTotal}`)}
                                                        </span>
                                                    </div>
                                                </td>
                                                <td>
                                                    <span className={`ord-chip sn-num ${r.returnRate <= 6 ? 'is-ok' : r.returnRate <= 12 ? 'is-warn' : 'is-bad'}`}>
                                                        {toLocaleDigits(`${r.returnRate}%`)}
                                                    </span>
                                                </td>
                                                <td className="sn-num font-semibold">
                                                    {r.avgDays !== null ? t(':count days', { count: toLocaleDigits(r.avgDays) }) : '—'}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="ord-mobile-list">
                                {perf.rows.map((r) => (
                                    <div key={r.key} className="ord-mob-card">
                                        <div className="ord-mcard-top">
                                            <CourierChip name={r.courier} />
                                            <SuccessRing rate={r.successRate} size={38} />
                                        </div>
                                        <div className="ord-mcard-grid">
                                            <div>
                                                <div className="text-[11px] font-bold text-[var(--mut)]">{t('Sent')}</div>
                                                <div className="text-[14px] font-extrabold sn-num">{t(':count pcs', { count: fmtInt(r.sent) })}</div>
                                            </div>
                                            <div>
                                                <div className="text-[11px] font-bold text-[var(--mut)]">{t('Return Rate')}</div>
                                                <div className="text-[14px] font-extrabold sn-num">{toLocaleDigits(`${r.returnRate}%`)}</div>
                                            </div>
                                            <div>
                                                <div className="text-[11px] font-bold text-[var(--mut)]">{t('Average time')}</div>
                                                <div className="text-[14px] font-extrabold sn-num">
                                                    {r.avgDays !== null ? t(':count days', { count: toLocaleDigits(r.avgDays) }) : '—'}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </Card>
            </div>
        </AppLayout>
    );
}
